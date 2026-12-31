<?php

namespace App\Support;

use App\Data\DueReminder;
use App\Data\ReminderRecipient;
use App\Enums\ReminderKind;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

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
 * An overdue Payment (Recorded mode) is told on its own, not through "needs action", and by days since it was due, not by
 * the lead time. The first Reminder is due from the first overdue day and for a week, so that a send the gate held back
 * or the mail server refused is tried again; the one follow-up is due a week after the first day, and for a week, only
 * for a Payment whose first Reminder went out to that person, and only while it is still unconfirmed. After that nothing
 * more is said: the "needs action" list keeps showing it.
 *
 * Who is told: every Owner, and the User of the Subscription's Holder. Someone who qualifies both ways is told once.
 * A Reminder in `$alreadySent` (see DueReminder::key) is never due again, whatever has changed since, the lead time
 * included.
 */
class Reminders
{
    /**
     * The days after the day a Payment was due on which its first Reminder may go out (1 is the first overdue day), and
     * the same span again for the follow-up, a week later.
     */
    public const OVERDUE_FIRST_WINDOW = 7;

    /**
     * The oldest a Payment can be and still be told about: past this, neither of its two Reminders can be due, and the
     * Reminders already sent need not be read.
     */
    public const OVERDUE_HORIZON = 14;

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
     * @param  iterable<Payment>  $overduePayments  The Payments of a Household in Recorded mode, each with its Subscription;
     *                                              only Due ones whose day has passed count. Pass none in Projected mode.
     * @return list<DueReminder>
     */
    public function due(iterable $subscriptions, array $recipients, CarbonImmutable $today, int $leadDays, array $alreadySent = [], iterable $overduePayments = []): array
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

        foreach ($overduePayments as $payment) {
            if (! $payment->isOverdueOn($today)) {
                continue;
            }

            foreach ($recipients as $recipient) {
                if (! $recipient->isFor($payment->subscription->holder_id)) {
                    continue;
                }

                $kind = $this->overdueKind($payment, $recipient->userId, $today, $sent);

                if ($kind === null) {
                    continue;
                }

                $reminder = new DueReminder($kind, $payment->subscription, CarbonImmutable::parse($payment->due_on->format('Y-m-d')), $today, $recipient->userId);

                $sent[$reminder->key()] = true;
                $due[] = $reminder;
            }
        }

        usort($due, fn (DueReminder $a, DueReminder $b) => [$a->date->format('Y-m-d'), $a->subscription->getKey(), $a->userId] <=> [$b->date->format('Y-m-d'), $b->subscription->getKey(), $b->userId]);

        return $due;
    }

    /**
     * Get which Reminder, if any, is due for one overdue Payment and one person: the first, in its week, or the follow-up,
     * in the week after, when the first was sent and this one has not been.
     *
     * @param  array<string, int|bool>  $sent  The keys of the Reminders already sent, as array keys
     */
    private function overdueKind(Payment $payment, int $userId, CarbonImmutable $today, array $sent): ?ReminderKind
    {
        $age = $this->daysSince($payment->due_on->format('Y-m-d'), $today);
        $key = fn (ReminderKind $kind) => DueReminder::keyOf($payment->subscription_id, $kind, $payment->due_on->format('Y-m-d'), $userId);

        return match (true) {
            $age >= 1 && $age <= self::OVERDUE_FIRST_WINDOW => isset($sent[$key(ReminderKind::PaymentOverdue)]) ? null : ReminderKind::PaymentOverdue,
            $age > self::OVERDUE_FIRST_WINDOW && $age <= self::OVERDUE_HORIZON => isset($sent[$key(ReminderKind::PaymentOverdue)]) && ! isset($sent[$key(ReminderKind::PaymentOverdueAgain)])
                ? ReminderKind::PaymentOverdueAgain
                : null,
            default => null,
        };
    }

    private function daysSince(string $date, CarbonImmutable $today): int
    {
        $difference = (new DateTimeImmutable($date))->diff(new DateTimeImmutable($today->format('Y-m-d')));

        return $difference->invert ? -$difference->days : $difference->days;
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
