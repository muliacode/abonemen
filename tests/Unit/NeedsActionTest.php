<?php

namespace Tests\Unit;

use App\Data\NeedsActionItem;
use App\Enums\CycleUnit;
use App\Enums\NeedsActionKind;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\NeedsAction;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * "Needs action" is a pure question: Subscriptions, today and a lead time in, ordered items out. Nothing here touches the database.
 */
class NeedsActionTest extends TestCase
{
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
            'status' => SubscriptionStatus::Active,
            'renews_automatically' => true,
            'cycle_count' => 1,
            'cycle_unit' => CycleUnit::Month,
            'next_payment_date' => '2027-03-20',
            'cycle_start_date' => '2027-02-20',
            ...$attributes,
        ]);
    }

    /**
     * @param  list<Subscription>  $subscriptions
     * @return list<NeedsActionItem>
     */
    private function items(array $subscriptions, int $lead = 3): array
    {
        return (new NeedsAction)->items($subscriptions, $this->today, $lead);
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

    public function test_an_ordinary_active_subscription_is_never_listed_however_close_its_payment(): void
    {
        $this->assertSame([], $this->items([
            $this->subscription(['next_payment_date' => '2027-03-10']),
            $this->subscription(['next_payment_date' => '2027-03-11']),
            $this->subscription(['next_payment_date' => '2027-03-01']),
        ]));
    }

    public function test_ended_subscriptions_and_a_plain_trial_without_dates_say_nothing(): void
    {
        $this->assertSame([], $this->items([
            $this->subscription(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-03-11']),
            $this->subscription(['status' => SubscriptionStatus::Trial]),
        ]));
    }

    public function test_a_trial_is_listed_by_its_cancel_by_date_once_that_is_within_the_lead_time(): void
    {
        $this->assertSame([], $this->items([$this->trial('2027-03-20', '2027-03-14')]));

        $items = $this->items([$trial = $this->trial('2027-03-20', '2027-03-13')]);

        $this->assertCount(1, $items);
        $this->assertSame(NeedsActionKind::TrialCancelBy, $items[0]->kind);
        $this->assertSame($trial, $items[0]->subscription);
        $this->assertSame('2027-03-13', $items[0]->date->format('Y-m-d'));
        $this->assertSame(3, $items[0]->days());
    }

    public function test_the_cancel_by_day_itself_is_still_listed_and_the_day_after_is_not(): void
    {
        $this->assertSame(NeedsActionKind::TrialCancelBy, $this->items([$this->trial('2027-03-10', '2027-03-10')])[0]->kind);

        // The cancel-by date passed: nothing is left to cancel, so what remains is the trial's last day.
        $items = $this->items([$this->trial('2027-03-12', '2027-03-09')]);

        $this->assertSame(NeedsActionKind::TrialEnds, $items[0]->kind);
        $this->assertSame('2027-03-12', $items[0]->date->format('Y-m-d'));
    }

    public function test_a_trial_that_will_just_stop_is_listed_by_the_day_it_ends(): void
    {
        $this->assertSame([], $this->items([$this->trial('2027-03-14', '2027-03-14', converts: false)]));

        $items = $this->items([$this->trial('2027-03-13', '2027-03-13', converts: false)]);

        $this->assertSame(NeedsActionKind::TrialEnds, $items[0]->kind);
        $this->assertStringContainsString('It stops by itself', $items[0]->reason());
    }

    public function test_a_trial_cancelled_after_its_cancel_by_date_is_listed_by_the_day_it_ends(): void
    {
        $items = $this->items([$this->trial('2027-03-12', '2027-03-05', attributes: ['ends_on' => '2027-04-12'])]);

        $this->assertSame(NeedsActionKind::TrialEnds, $items[0]->kind);
        $this->assertSame('Free trial ends in 2 days. You cancelled it, so it ends on 12 April.', $items[0]->reason());
    }

    public function test_a_commitment_end_date_feeds_the_cancel_by_item(): void
    {
        $items = $this->items([
            $this->subscription(['commitment_ends_on' => '2027-03-14']),
            $commitment = $this->subscription(['commitment_ends_on' => '2027-03-12']),
        ]);

        $this->assertCount(1, $items);
        $this->assertSame(NeedsActionKind::CommitmentCancelBy, $items[0]->kind);
        $this->assertSame($commitment, $items[0]->subscription);
        $this->assertSame('Minimum term ends in 2 days. Cancel by 12 March to avoid being charged for the next period.', $items[0]->reason());
    }

    public function test_a_commitment_that_has_ended_says_nothing(): void
    {
        $this->assertSame([], $this->items([$this->subscription(['commitment_ends_on' => '2027-03-09'])]));
    }

    public function test_a_cancelled_subscription_cannot_be_cancelled_again_so_its_commitment_is_not_listed(): void
    {
        $this->assertSame([], $this->items([$this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-06-01', 'commitment_ends_on' => '2027-03-12'])]));
    }

    public function test_a_subscription_with_two_dates_is_listed_once_by_the_earlier(): void
    {
        $items = $this->items([$this->trial('2027-03-12', '2027-03-12', attributes: ['commitment_ends_on' => '2027-03-11'])]);

        $this->assertCount(1, $items);
        $this->assertSame(NeedsActionKind::CommitmentCancelBy, $items[0]->kind);
    }

    public function test_an_overdue_renew_by_date_does_not_hide_a_cancel_by_deadline(): void
    {
        $items = $this->items([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-01', 'commitment_ends_on' => '2027-03-12'])]);

        $this->assertCount(1, $items);
        $this->assertSame(NeedsActionKind::CommitmentCancelBy, $items[0]->kind);
    }

    public function test_a_paused_subscription_is_listed_before_it_resumes(): void
    {
        $this->assertSame([], $this->items([$this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-14'])]));

        $items = $this->items([
            $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-13']),
            $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-10']),
        ]);

        $this->assertSame([NeedsActionKind::Resumes, NeedsActionKind::Resumes], array_map(fn ($item) => $item->kind, $items));
        $this->assertSame(['2027-03-10', '2027-03-13'], array_map(fn ($item) => $item->date->format('Y-m-d'), $items));
    }

    public function test_a_cancelled_subscription_is_listed_before_it_ends_but_not_on_the_day_it_ends(): void
    {
        $this->assertSame([], $this->items([
            $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-14']),
            $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-10']),
        ]));

        $items = $this->items([$this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-13'])]);

        $this->assertSame(NeedsActionKind::Ends, $items[0]->kind);
        $this->assertSame('Ends in 3 days, on 13 March. You can still change your mind before then.', $items[0]->reason());
    }

    public function test_a_subscription_that_renews_by_hand_is_listed_near_its_date_and_after_it_has_passed(): void
    {
        $this->assertSame([], $this->items([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-14'])]));

        $items = $this->items([
            $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-12']),
            $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-01-02']),
        ]);

        $this->assertSame(['2027-01-02', '2027-03-12'], array_map(fn ($item) => $item->date->format('Y-m-d'), $items));
        $this->assertTrue($items[0]->isOverdue());
        $this->assertFalse($items[1]->isOverdue());
        $this->assertSame(NeedsActionKind::RenewBy, $items[0]->kind);
    }

    public function test_a_subscription_that_renews_by_hand_is_not_listed_while_it_is_paused_cancelled_or_ended(): void
    {
        $this->assertSame([], $this->items([
            $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-01', 'status' => SubscriptionStatus::Ended]),
            $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-01', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-06-01']),
            $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-01', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-06-01']),
        ]));
    }

    public function test_the_wording_says_renew_by_and_never_payment_on_for_a_subscription_that_does_not_renew_automatically(): void
    {
        $upcoming = $this->items([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-11'])])[0];
        $passed = $this->items([$this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-01'])])[0];

        $this->assertSame('Renew by tomorrow. It does not renew by itself.', $upcoming->reason());
        $this->assertSame('The day to renew by, 1 March, has passed. Renew it and set the new date, or end it if you are done with it.', $passed->reason());
        $this->assertStringNotContainsStringIgnoringCase('payment', $upcoming->reason().$passed->reason());
    }

    public function test_the_reason_for_a_trial_names_when_it_ends_and_the_cancel_by_date(): void
    {
        $item = $this->items([$this->trial('2027-03-12', '2027-03-12')])[0];

        $this->assertSame('Free trial ends in 2 days. Cancel by 12 March to avoid being charged.', $item->reason());
    }

    public function test_items_are_ordered_by_date_then_by_kind_then_by_subscription(): void
    {
        $resumes = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);
        $cancelBy = $this->trial('2027-03-11', '2027-03-11');
        $second = $this->trial('2027-03-11', '2027-03-11');
        $overdue = $this->subscription(['renews_automatically' => false, 'next_payment_date' => '2027-03-02']);
        $early = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-10']);

        $items = $this->items([$resumes, $second, $early, $cancelBy, $overdue]);

        $this->assertSame([$overdue, $early, $cancelBy, $second, $resumes], array_map(fn ($item) => $item->subscription, $items));
    }

    public function test_a_longer_lead_time_lists_more(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-17']);

        $this->assertSame([], $this->items([$subscription], 3));
        $this->assertCount(1, $this->items([$subscription], 7));
    }

    public function test_the_reason_reads_in_the_language_in_effect_when_it_is_asked(): void
    {
        $item = $this->items([$this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11'])])[0];

        $this->assertStringStartsWith('Starts again tomorrow.', $item->reason());

        app()->setLocale('nl');

        $this->assertStringStartsNotWith('Starts again', $item->reason());
    }

    private function payment(Subscription $subscription, string $dueOn, PaymentStatus $status = PaymentStatus::Due): Payment
    {
        return (new Payment)->forceFill(['id' => ++$this->ids, 'subscription_id' => $subscription->id, 'due_on' => $dueOn, 'status' => $status])->setRelation('subscription', $subscription);
    }

    /**
     * @param  list<Subscription>  $subscriptions
     * @param  list<Payment>  $payments
     * @return list<NeedsActionItem>
     */
    private function itemsWithPayments(array $subscriptions, array $payments): array
    {
        return (new NeedsAction)->items($subscriptions, $this->today, 3, $payments);
    }

    public function test_an_overdue_payment_is_an_item_dated_by_its_day_however_far_back(): void
    {
        $subscription = $this->subscription();

        $items = $this->itemsWithPayments([$subscription], [$this->payment($subscription, '2027-01-05')]);

        $this->assertCount(1, $items);
        $this->assertSame(NeedsActionKind::PaymentOverdue, $items[0]->kind);
        $this->assertSame('2027-01-05', $items[0]->date->format('Y-m-d'));
        $this->assertTrue($items[0]->isOverdue());
    }

    public function test_a_payment_due_today_or_later_or_already_confirmed_is_not_overdue(): void
    {
        $subscription = $this->subscription();

        $this->assertSame([], $this->itemsWithPayments([$subscription], [
            $this->payment($subscription, '2027-03-10'),
            $this->payment($subscription, '2027-03-12'),
            $this->payment($subscription, '2027-03-01', PaymentStatus::Paid),
            $this->payment($subscription, '2027-03-02', PaymentStatus::Skipped),
        ]));
    }

    public function test_several_overdue_payments_of_one_subscription_are_one_item_dated_by_the_oldest(): void
    {
        $subscription = $this->subscription();
        $other = $this->subscription();

        $items = $this->itemsWithPayments([$subscription, $other], [
            $this->payment($subscription, '2027-03-05'),
            $this->payment($subscription, '2027-02-05'),
            $this->payment($other, '2027-03-08'),
            $this->payment($subscription, '2027-01-05'),
        ]);

        $this->assertCount(2, $items);
        $this->assertSame($subscription->id, $items[0]->subscription->id);
        $this->assertSame('2027-01-05', $items[0]->date->format('Y-m-d'));
        $this->assertSame(['2027-01-05', '2027-02-05', '2027-03-05'], array_map(fn (Payment $payment) => $payment->due_on->format('Y-m-d'), $items[0]->payments));
        $this->assertCount(1, $items[1]->payments);
    }

    public function test_an_overdue_payment_does_not_hide_a_deadline_nor_the_other_way_round(): void
    {
        $subscription = $this->trial('2027-03-12', '2027-03-12');

        $items = $this->itemsWithPayments([$subscription], [$this->payment($subscription, '2027-03-01')]);

        $this->assertSame([NeedsActionKind::PaymentOverdue, NeedsActionKind::TrialCancelBy], array_map(fn (NeedsActionItem $item) => $item->kind, $items));
    }

    public function test_the_overdue_payment_of_an_ended_subscription_is_still_asked_about(): void
    {
        $ended = $this->subscription(['status' => SubscriptionStatus::Ended]);

        $this->assertCount(1, $this->itemsWithPayments([], [$this->payment($ended, '2027-03-01')]));
    }

    public function test_without_payments_nothing_about_payments_is_listed(): void
    {
        $this->assertSame([], $this->items([$this->subscription(['next_payment_date' => '2027-02-01'])]));
    }

    public function test_the_year_is_named_only_when_it_is_not_this_year(): void
    {
        $thisYear = $this->items([$this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-13'])])[0];

        $this->assertStringNotContainsString('2027', $thisYear->reason());

        $newYear = (new NeedsAction)->items(
            [$this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-01-02'])],
            CarbonImmutable::parse('2026-12-31'),
            3,
        )[0];

        $this->assertStringContainsString('2 January 2027', $newYear->reason());
    }
}
