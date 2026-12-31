<?php

namespace App\Support;

use App\Data\DueReminder;
use App\Data\ReminderRecipient;
use App\Enums\ReminderKind;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Who is sent which Reminder, and when: the one place that decides it (ADR 0018).
 *
 * `due()` is pure. Subscriptions, the people who may be told, today, the lead time and the Reminders already sent go in;
 * the Reminders to send now come out. Nothing is read from the database or the clock, and only plain columns (status,
 * dates) are looked at, so no protected value is decrypted here. The command that sends and the mail that is sent are
 * thin around it.
 *
 * What a Subscription is reminded of is what "needs action" says about it (NeedsAction, ADR 0017), minus the day a
 * Cancelled one ends and a "renew by" date that has passed (a Reminder is for what is ahead, never for what is gone),
 * plus the payment of an Active Subscription that renews by itself, which "needs action" leaves out because nothing is
 * asked of anyone. So a Subscription is told about one event at a time, its cancel-by deadline before anything else,
 * and that event is told when its date is no more than the lead time away.
 *
 * Who is told: every Owner, and the User of the Subscription's Holder. Someone who qualifies both ways is told once.
 * A Reminder in `$alreadySent` (see DueReminder::key) is never due again, whatever has changed since, the lead time
 * included.
 */
class Reminders
{
    public function __construct(private NeedsAction $needsAction)
    {
        //
    }

    /**
     * Get the Reminders to send, ordered by date, then by Subscription and User, so that a run is always the same.
     *
     * @param  iterable<Subscription>  $subscriptions
     * @param  list<ReminderRecipient>  $recipients  Everyone who may be sent Reminders in the Household
     * @param  list<string>  $alreadySent  The keys (DueReminder::key) of the Reminders already sent
     * @return list<DueReminder>
     */
    public function due(iterable $subscriptions, array $recipients, CarbonImmutable $today, int $leadDays, array $alreadySent = []): array
    {
        $sent = array_flip($alreadySent);
        $due = [];

        foreach ($this->events($subscriptions, $today, $leadDays) as [$kind, $subscription, $date]) {
            foreach ($recipients as $recipient) {
                if (! $recipient->isFor($subscription->holder_id)) {
                    continue;
                }

                $reminder = new DueReminder($kind, $subscription, $date, $today, $recipient->userId);

                // Once per person, however many ways they qualify and however many times this is asked.
                if (isset($sent[$reminder->key()])) {
                    continue;
                }

                $sent[$reminder->key()] = true;
                $due[] = $reminder;
            }
        }

        usort($due, fn (DueReminder $a, DueReminder $b) => [$a->date->format('Y-m-d'), $a->subscription->getKey(), $a->userId] <=> [$b->date->format('Y-m-d'), $b->subscription->getKey(), $b->userId]);

        return $due;
    }

    /**
     * Get the one event each Subscription has a Reminder for now, with the day it falls on.
     *
     * @param  iterable<Subscription>  $subscriptions
     * @return list<array{ReminderKind, Subscription, CarbonImmutable}>
     */
    private function events(iterable $subscriptions, CarbonImmutable $today, int $leadDays): array
    {
        $subscriptions = is_array($subscriptions) ? $subscriptions : iterator_to_array($subscriptions, false);
        $events = [];
        $listed = [];

        foreach ($this->needsAction->items($subscriptions, $today, $leadDays) as $item) {
            $listed[$item->subscription->getKey()] = true;
            $kind = ReminderKind::fromNeedsAction($item->kind);

            // A "renew by" date that has passed stays on the list for as long as it is open, but is not a Reminder.
            if ($kind !== null && ! $item->isOverdue()) {
                $events[] = [$kind, $item->subscription, $item->date];
            }
        }

        foreach ($subscriptions as $subscription) {
            if (! isset($listed[$subscription->getKey()]) && $this->paysSoon($subscription, $today, $leadDays)) {
                $events[] = [ReminderKind::Payment, $subscription, $subscription->next_payment_date];
            }
        }

        return $events;
    }

    /**
     * Whether an Active Subscription that renews by itself is paid within the lead time, today included.
     *
     * A payment that has passed is not told, and neither is one of anything that is not Active: a Trial pays when it
     * converts (that is its own Reminder), a Paused one pays nothing, and an Ended one is over.
     */
    private function paysSoon(Subscription $subscription, CarbonImmutable $today, int $leadDays): bool
    {
        if ($subscription->status !== SubscriptionStatus::Active || ! $subscription->renews_automatically) {
            return false;
        }

        $date = $subscription->next_payment_date->format('Y-m-d');

        return $date >= $today->format('Y-m-d') && $date <= $today->addDays($leadDays)->format('Y-m-d');
    }
}
