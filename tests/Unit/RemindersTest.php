<?php

namespace Tests\Unit;

use App\Data\DueReminder;
use App\Data\ReminderRecipient;
use App\Enums\CycleUnit;
use App\Enums\PaymentStatus;
use App\Enums\ReminderKind;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\NeedsAction;
use App\Support\Reminders;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Who is sent which Reminder, and when, is a pure question: Subscriptions, recipients, today, a lead time and what was
 * already sent go in, Reminders come out. Nothing here touches the database.
 */
class RemindersTest extends TestCase
{
    private const OWNER = 1;

    private const OTHER_OWNER = 2;

    private const HOLDER = 3;

    private const STRANGER = 4;

    private CarbonImmutable $today;

    private int $ids = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = CarbonImmutable::parse('2027-03-10');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscription(array $attributes = []): Subscription
    {
        return (new Subscription)->forceFill([
            'id' => ++$this->ids,
            'holder_id' => 30,
            'status' => SubscriptionStatus::Active,
            'renews_automatically' => true,
            'cycle_count' => 1,
            'cycle_unit' => CycleUnit::Month,
            'next_payment_date' => '2027-03-20',
            'cycle_start_date' => '2027-02-20',
            ...$attributes,
        ]);
    }

    private function trial(string $endsOn, ?string $cancelBy = null, bool $converts = true, array $attributes = []): Subscription
    {
        return $this->subscription([
            'status' => SubscriptionStatus::Trial,
            'trial_ends_on' => $endsOn,
            'trial_cancel_by' => $cancelBy ?? $endsOn,
            'trial_converts' => $converts,
            'next_payment_date' => $endsOn,
            ...$attributes,
        ]);
    }

    /**
     * Two Owners, the Holder of the Subscriptions above (Member 30) and somebody else (Member 40).
     *
     * @return list<ReminderRecipient>
     */
    private function everyone(): array
    {
        return [
            new ReminderRecipient(self::OWNER, true, 10),
            new ReminderRecipient(self::OTHER_OWNER, true, 20),
            new ReminderRecipient(self::HOLDER, false, 30),
            new ReminderRecipient(self::STRANGER, false, 40),
        ];
    }

    /**
     * @param  list<Subscription>  $subscriptions
     * @param  list<string>  $sent
     * @return list<DueReminder>
     */
    private function due(array $subscriptions, ?array $recipients = null, int $lead = 3, array $sent = []): array
    {
        return (new Reminders(new NeedsAction))->due($subscriptions, $recipients ?? $this->everyone(), $this->today, $lead, $sent);
    }

    /**
     * @param  list<DueReminder>  $reminders
     * @return list<string>
     */
    private function summary(array $reminders): array
    {
        return array_map(fn (DueReminder $due) => "{$due->kind->value} {$due->date->format('Y-m-d')} #{$due->subscription->getKey()} user {$due->userId}", $reminders);
    }

    public function test_an_automatic_payment_within_the_lead_time_is_a_reminder(): void
    {
        $reminders = $this->due([$this->subscription(['next_payment_date' => '2027-03-13'])]);

        $this->assertSame(
            ['payment 2027-03-13 #1 user 1', 'payment 2027-03-13 #1 user 2', 'payment 2027-03-13 #1 user 3'],
            $this->summary($reminders),
        );
    }

    public function test_the_lead_time_window_runs_from_today_to_today_plus_the_lead_time_inclusive(): void
    {
        $sub = fn (string $date) => $this->subscription(['next_payment_date' => $date]);

        $this->assertNotSame([], $this->due([$sub('2027-03-10')]), 'today is in');
        $this->assertNotSame([], $this->due([$sub('2027-03-13')]), 'the last day of the lead time is in');
        $this->assertSame([], $this->due([$sub('2027-03-14')]), 'one day further is out');
        $this->assertSame([], $this->due([$sub('2027-03-09')]), 'a payment that has passed is never a reminder');
    }

    public function test_the_lead_time_is_the_one_asked_with(): void
    {
        $subscription = $this->subscription(['next_payment_date' => '2027-03-17']);

        $this->assertSame([], $this->due([$subscription], lead: 3));
        $this->assertNotSame([], $this->due([$subscription], lead: 7));
    }

    public function test_a_subscription_that_does_not_renew_by_itself_is_told_as_renew_by_not_payment(): void
    {
        $reminders = $this->due([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-12'])]);

        $this->assertSame([ReminderKind::RenewBy], array_values(array_unique(array_map(fn (DueReminder $due) => $due->kind, $reminders), SORT_REGULAR)));
        $this->assertCount(3, $reminders);
    }

    public function test_a_renew_by_date_that_has_passed_is_not_a_reminder_though_it_is_still_on_the_needs_action_list(): void
    {
        $this->assertSame([], $this->due([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-05'])]));
    }

    public function test_trial_and_commitment_deadlines_are_reminders_of_their_own_kind(): void
    {
        $trial = $this->trial('2027-03-12', cancelBy: '2027-03-11');
        $commitment = $this->subscription(['commitment_ends_on' => '2027-03-13', 'next_payment_date' => '2027-04-20']);

        $reminders = $this->due([$trial, $commitment], [new ReminderRecipient(self::OWNER, true, 10)]);

        $this->assertSame(
            ['trial-cancel-by 2027-03-11 #1 user 1', 'commitment-cancel-by 2027-03-13 #2 user 1'],
            $this->summary($reminders),
        );
    }

    public function test_the_end_of_a_trial_is_a_reminder_once_there_is_nothing_left_to_cancel(): void
    {
        $reminders = $this->due([$this->trial('2027-03-12', cancelBy: '2027-03-08')], [new ReminderRecipient(self::OWNER, true, 10)]);

        $this->assertSame(['trial-ends 2027-03-12 #1 user 1'], $this->summary($reminders));
    }

    public function test_a_trial_that_stops_by_itself_is_still_told_when_it_ends(): void
    {
        $reminders = $this->due([$this->trial('2027-03-11', converts: false, attributes: ['trial_cancel_by' => null])], [new ReminderRecipient(self::OWNER, true, 10)]);

        $this->assertSame(['trial-ends 2027-03-11 #1 user 1'], $this->summary($reminders));
    }

    public function test_a_paused_subscription_resuming_is_a_reminder(): void
    {
        $paused = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);

        $this->assertSame(['resumes 2027-03-11 #1 user 1'], $this->summary($this->due([$paused], [new ReminderRecipient(self::OWNER, true, 10)])));
    }

    public function test_a_cancel_by_deadline_speaks_for_a_subscription_before_its_payment(): void
    {
        $subscription = $this->subscription(['commitment_ends_on' => '2027-03-12', 'next_payment_date' => '2027-03-11']);

        $reminders = $this->due([$subscription], [new ReminderRecipient(self::OWNER, true, 10)]);

        $this->assertSame(['commitment-cancel-by 2027-03-12 #1 user 1'], $this->summary($reminders));
    }

    public function test_ended_cancelled_and_other_subscriptions_that_cost_nothing_ahead_are_never_reminders(): void
    {
        $this->assertSame([], $this->due([
            $this->subscription(['status' => SubscriptionStatus::Ended, 'next_payment_date' => '2027-03-11', 'ends_on' => '2027-03-11']),
            $this->subscription(['status' => SubscriptionStatus::Cancelled, 'next_payment_date' => '2027-03-11', 'ends_on' => '2027-03-12']),
            $this->subscription(['status' => SubscriptionStatus::Paused, 'next_payment_date' => '2027-03-11', 'resume_on' => '2027-06-01']),
            $this->subscription(['status' => SubscriptionStatus::Trial, 'next_payment_date' => '2027-03-11']),
        ]));
    }

    public function test_every_owner_is_told_of_every_subscription(): void
    {
        $reminders = $this->due([$this->subscription(['holder_id' => 40, 'next_payment_date' => '2027-03-11'])]);

        $this->assertSame([self::OWNER, self::OTHER_OWNER, self::STRANGER], array_map(fn (DueReminder $due) => $due->userId, $reminders));
    }

    public function test_a_holder_who_is_not_an_owner_is_told_only_of_what_they_hold(): void
    {
        $reminders = $this->due([
            $this->subscription(['holder_id' => 30, 'next_payment_date' => '2027-03-11']),
            $this->subscription(['holder_id' => 10, 'next_payment_date' => '2027-03-11']),
        ], [new ReminderRecipient(self::HOLDER, false, 30)]);

        $this->assertSame(['payment 2027-03-11 #1 user 3'], $this->summary($reminders));
    }

    public function test_someone_who_qualifies_both_as_owner_and_as_holder_is_told_once(): void
    {
        $reminders = $this->due(
            [$this->subscription(['holder_id' => 10, 'next_payment_date' => '2027-03-11'])],
            [new ReminderRecipient(self::OWNER, true, 10)],
        );

        $this->assertCount(1, $reminders);
    }

    public function test_the_same_person_listed_twice_is_still_told_once(): void
    {
        $recipients = [new ReminderRecipient(self::OWNER, true, 10), new ReminderRecipient(self::OWNER, true, 10)];

        $this->assertCount(1, $this->due([$this->subscription(['next_payment_date' => '2027-03-11'])], $recipients));
    }

    public function test_a_reminder_that_was_sent_is_not_due_again_but_the_others_still_are(): void
    {
        $subscription = $this->subscription(['next_payment_date' => '2027-03-11']);
        $sent = [DueReminder::keyOf(1, ReminderKind::Payment, '2027-03-11', self::OWNER)];

        $this->assertSame([self::OTHER_OWNER, self::HOLDER], array_map(fn (DueReminder $due) => $due->userId, $this->due([$subscription], sent: $sent)));
    }

    public function test_a_reminder_that_was_sent_stays_sent_when_the_lead_time_is_changed(): void
    {
        $subscription = $this->subscription(['next_payment_date' => '2027-03-11']);
        $everything = array_map(fn (DueReminder $due) => $due->key(), $this->due([$subscription], lead: 3));

        $this->assertSame([], $this->due([$subscription], lead: 10, sent: $everything));
        $this->assertSame([], $this->due([$subscription], lead: 1, sent: $everything));
    }

    public function test_a_payment_on_a_new_date_is_a_new_reminder(): void
    {
        $sent = [DueReminder::keyOf(1, ReminderKind::Payment, '2027-03-11', self::OWNER)];
        $next = $this->subscription(['next_payment_date' => '2027-03-12']);

        $this->assertContains(self::OWNER, array_map(fn (DueReminder $due) => $due->userId, $this->due([$next], sent: $sent)));
    }

    public function test_the_order_is_by_date_then_subscription_then_user_whatever_order_things_come_in(): void
    {
        $later = $this->subscription(['next_payment_date' => '2027-03-12']);
        $sooner = $this->subscription(['next_payment_date' => '2027-03-11']);
        $recipients = [new ReminderRecipient(self::OTHER_OWNER, true, 20), new ReminderRecipient(self::OWNER, true, 10)];

        $this->assertSame(
            ['payment 2027-03-11 #2 user 1', 'payment 2027-03-11 #2 user 2', 'payment 2027-03-12 #1 user 1', 'payment 2027-03-12 #1 user 2'],
            $this->summary($this->due([$later, $sooner], $recipients)),
        );
    }

    public function test_nobody_to_tell_means_no_reminders(): void
    {
        $this->assertSame([], $this->due([$this->subscription(['next_payment_date' => '2027-03-11'])], []));
    }

    /**
     * The Reminders for overdue Payments of Subscriptions held by Member 30, with the lead time irrelevant to them.
     *
     * @param  list<Payment>  $payments
     * @param  list<string>  $sent
     * @return list<DueReminder>
     */
    private function overdue(array $payments, array $sent = [], ?array $recipients = null): array
    {
        return (new Reminders(new NeedsAction))->due([], $recipients ?? $this->everyone(), $this->today, 3, $sent, $payments);
    }

    private function payment(Subscription $subscription, string $dueOn, PaymentStatus $status = PaymentStatus::Due): Payment
    {
        return (new Payment)->forceFill(['id' => ++$this->ids, 'subscription_id' => $subscription->id, 'due_on' => $dueOn, 'status' => $status])->setRelation('subscription', $subscription);
    }

    private function sentOf(Subscription $subscription, ReminderKind $kind, string $dueOn, int ...$users): array
    {
        return array_map(fn (int $user) => DueReminder::keyOf($subscription->id, $kind, $dueOn, $user), $users);
    }

    public function test_the_first_overdue_day_is_the_first_reminder_to_every_owner_and_the_holder(): void
    {
        $subscription = $this->subscription();

        $this->assertSame(
            ['payment-overdue 2027-03-09 #1 user 1', 'payment-overdue 2027-03-09 #1 user 2', 'payment-overdue 2027-03-09 #1 user 3'],
            $this->summary($this->overdue([$this->payment($subscription, '2027-03-09')])),
        );
    }

    public function test_a_payment_due_today_is_not_overdue_and_is_not_told_as_overdue(): void
    {
        $this->assertSame([], $this->overdue([$this->payment($this->subscription(), '2027-03-10')]));
    }

    public function test_a_payment_that_was_confirmed_is_never_told(): void
    {
        $subscription = $this->subscription();

        $this->assertSame([], $this->overdue([
            $this->payment($subscription, '2027-03-09', PaymentStatus::Paid),
            $this->payment($subscription, '2027-03-08', PaymentStatus::Skipped),
        ]));
    }

    public function test_the_first_reminder_stays_due_for_a_week_so_a_send_that_failed_is_tried_again_and_then_it_stops(): void
    {
        $subscription = $this->subscription();

        // Due 2027-03-03: it is overdue by 7 days on the 10th, the last day the first reminder can go.
        $this->assertCount(3, $this->overdue([$this->payment($subscription, '2027-03-03')]));
        // Due 2027-03-02: 8 days, the first reminder is no longer sent when it never went out.
        $this->assertSame([], $this->overdue([$this->payment($subscription, '2027-03-02')]));
    }

    public function test_the_first_reminder_is_never_sent_twice(): void
    {
        $subscription = $this->subscription();
        $sent = $this->sentOf($subscription, ReminderKind::PaymentOverdue, '2027-03-09', self::OWNER, self::OTHER_OWNER, self::HOLDER);

        $this->assertSame([], $this->overdue([$this->payment($subscription, '2027-03-09')], $sent));
    }

    public function test_one_follow_up_is_due_a_week_later_for_those_who_were_sent_the_first(): void
    {
        $subscription = $this->subscription();
        $sent = $this->sentOf($subscription, ReminderKind::PaymentOverdue, '2027-03-02', self::OWNER, self::HOLDER);

        // Due 2027-03-02, so 8 days overdue on 2027-03-10: the other Owner was never sent the first and is not sent this.
        $this->assertSame(
            ['payment-overdue-again 2027-03-02 #1 user 1', 'payment-overdue-again 2027-03-02 #1 user 3'],
            $this->summary($this->overdue([$this->payment($subscription, '2027-03-02')], $sent)),
        );
    }

    public function test_the_follow_up_is_never_sent_twice_and_nothing_follows_it(): void
    {
        $subscription = $this->subscription();
        $first = $this->sentOf($subscription, ReminderKind::PaymentOverdue, '2027-03-02', self::OWNER);
        $both = [...$first, ...$this->sentOf($subscription, ReminderKind::PaymentOverdueAgain, '2027-03-02', self::OWNER)];

        $this->assertSame([], $this->overdue([$this->payment($subscription, '2027-03-02')], $both, [new ReminderRecipient(self::OWNER, true, 10)]));
    }

    public function test_the_follow_up_stays_due_for_a_week_and_then_the_payment_is_left_alone(): void
    {
        $subscription = $this->subscription();
        $owner = [new ReminderRecipient(self::OWNER, true, 10)];

        // 14 days overdue is the last day of the follow-up window, 15 is past it.
        $this->assertCount(1, $this->overdue([$this->payment($subscription, '2027-02-24')], $this->sentOf($subscription, ReminderKind::PaymentOverdue, '2027-02-24', self::OWNER), $owner));
        $this->assertSame([], $this->overdue([$this->payment($subscription, '2027-02-23')], $this->sentOf($subscription, ReminderKind::PaymentOverdue, '2027-02-23', self::OWNER), $owner));
    }

    public function test_a_stranger_is_not_told_about_what_someone_else_holds(): void
    {
        $subscription = $this->subscription(['holder_id' => 40]);

        $this->assertSame(
            ['payment-overdue 2027-03-09 #1 user 1', 'payment-overdue 2027-03-09 #1 user 2', 'payment-overdue 2027-03-09 #1 user 4'],
            $this->summary($this->overdue([$this->payment($subscription, '2027-03-09')])),
        );
    }

    public function test_each_overdue_payment_is_its_own_reminder(): void
    {
        $subscription = $this->subscription();
        $owner = [new ReminderRecipient(self::OWNER, true, 10)];

        $this->assertSame(
            ['payment-overdue 2027-03-08 #1 user 1', 'payment-overdue 2027-03-09 #1 user 1'],
            $this->summary($this->overdue([$this->payment($subscription, '2027-03-09'), $this->payment($subscription, '2027-03-08')], [], $owner)),
        );
    }

    public function test_an_overdue_payment_never_replaces_the_subscriptions_deadline_reminder(): void
    {
        $subscription = $this->trial('2027-03-12', '2027-03-12');

        $reminders = (new Reminders(new NeedsAction))->due([$subscription], [new ReminderRecipient(self::OWNER, true, 10)], $this->today, 3, [], [$this->payment($subscription, '2027-03-09')]);

        $this->assertSame(['payment-overdue 2027-03-09 #1 user 1', 'trial-cancel-by 2027-03-12 #1 user 1'], $this->summary($reminders));
    }

    public function test_a_reminder_has_a_stable_key_made_of_subscription_kind_date_and_user(): void
    {
        $this->assertSame('7|commitment-cancel-by|2027-03-12|3', DueReminder::keyOf(7, ReminderKind::CommitmentCancelBy, CarbonImmutable::parse('2027-03-12'), 3));
    }
}
