<?php

namespace Tests\Feature\Payments;

use App\Actions\Payments\GenerateDuePayments;
use App\Actions\Subscriptions\RecordPriceChange;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\ValueObjects\Money;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * In Recorded mode a scheduled command makes a Due Payment for each charge, on its day in the Household's time zone, with
 * no duplicates, catching up after downtime, and respecting the lifecycle (ADR 0004, 0019).
 */
class GenerateDuePaymentsTest extends TestCase
{
    use BuildsPayments, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    /**
     * A monthly Subscription added on 5 January that is paid on the 10th.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function monthlyOnThe10th(array $attributes = []): Subscription
    {
        $this->travelTo('2027-01-05 12:00:00');

        return $this->subscription([
            'price_minor' => 999,
            'cycle_start_date' => '2027-01-10',
            'next_payment_date' => '2027-01-10',
            ...$attributes,
        ]);
    }

    public function test_a_projected_household_gets_no_payments(): void
    {
        $this->monthlyOnThe10th();

        $this->generateAt('2027-04-10 09:00:00');

        $this->assertSame([], $this->paymentDays());
    }

    public function test_each_charge_becomes_a_due_payment_on_its_day(): void
    {
        $subscription = $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        // 21:00 UTC is 23:00 on 9 April in Amsterdam.
        $this->generateAt('2027-04-09 21:00:00');
        $this->assertSame([], $this->paymentDays(), 'Nothing is due before its day.');

        $this->generateAt('2027-04-10 00:30:00');

        $payment = Payment::sole();
        $this->assertSame('2027-04-10', $payment->due_on->format('Y-m-d'));
        $this->assertSame(PaymentStatus::Due, $payment->status);
        $this->assertSame($subscription->id, $payment->subscription_id);
        $this->assertSame($this->household->id, $payment->household_id);
        $this->assertNull($payment->amount_minor);
    }

    public function test_switching_to_recorded_starts_on_the_switch_date_with_no_backfill(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');

        $this->record();

        // 10 January, 10 February and 10 March are not invented.
        $this->assertSame([], $this->paymentDays());
        $this->assertSame('2027-03-15', $this->household->fresh()->recorded_since->format('Y-m-d'));

        $this->generateAt('2027-04-10 09:00:00');

        $this->assertSame(['2027-04-10'], $this->paymentDays());
    }

    public function test_a_charge_on_the_switch_date_is_due_at_once(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-10 12:00:00');

        $this->record();

        $this->assertSame(['2027-03-10'], $this->paymentDays());
    }

    public function test_running_it_again_makes_no_duplicates(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        $this->generateAt('2027-04-10 09:00:00');
        $this->generateAt('2027-04-10 09:00:00');
        $this->generateAt('2027-04-10 18:00:00');
        $this->generateAt('2027-04-11 00:10:00');

        $this->assertSame(['2027-04-10'], $this->paymentDays());
        $this->assertSame(0, app(GenerateDuePayments::class)->handle());
    }

    public function test_it_catches_up_on_the_days_missed_during_downtime(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $this->generateAt('2027-04-10 09:00:00');

        // Nothing ran for three months.
        $this->generateAt('2027-07-12 09:00:00');

        $this->assertSame(['2027-04-10', '2027-05-10', '2027-06-10', '2027-07-10'], $this->paymentDays());
    }

    public function test_a_payment_that_was_settled_is_not_made_again(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $this->generateAt('2027-04-10 09:00:00');

        Payment::sole()->update(['status' => PaymentStatus::Skipped]);
        $this->generateAt('2027-04-10 15:00:00');

        $this->assertSame([PaymentStatus::Skipped], Payment::all()->pluck('status')->all());
    }

    public function test_the_day_is_the_households_own(): void
    {
        $this->household->update(['timezone' => 'Pacific/Auckland']);
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        // 10:00 UTC on 9 April is 22:00 on 9 April in Auckland; 12:30 UTC is 00:30 on 10 April there.
        $this->generateAt('2027-04-09 10:00:00');
        $this->assertSame([], $this->paymentDays());

        $this->generateAt('2027-04-09 12:30:00');
        $this->assertSame(['2027-04-10'], $this->paymentDays());
    }

    public function test_a_subscription_added_today_gets_todays_payment_even_after_the_first_run(): void
    {
        $this->travelTo('2027-03-15 08:00:00');
        $this->record();
        $this->generateAt('2027-03-15 09:00:00');

        $this->travelTo('2027-03-15 14:00:00');
        $added = $this->subscription(['cycle_start_date' => '2027-03-15', 'next_payment_date' => '2027-03-15']);

        $this->generateAt('2027-03-15 15:00:00');

        $this->assertSame(['2027-03-15'], $this->paymentDays($added->id));
    }

    public function test_a_subscription_gets_no_payments_from_before_it_was_added(): void
    {
        $this->travelTo('2027-03-15 08:00:00');
        $this->record();

        // Started in January, but entered today.
        $added = $this->subscription(['cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-04-10']);
        $this->generateAt('2027-03-15 09:00:00');
        $this->assertSame([], $this->paymentDays($added->id));

        $this->generateAt('2027-04-10 09:00:00');
        $this->assertSame(['2027-04-10'], $this->paymentDays($added->id));
    }

    public function test_a_paused_subscription_makes_no_payments_and_does_not_catch_up_when_it_resumes(): void
    {
        $subscription = $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $this->generateAt('2027-04-10 09:00:00');

        $subscription->update(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-05-20']);
        $this->generateAt('2027-05-10 09:00:00');
        $this->generateAt('2027-05-11 09:00:00');
        $this->assertSame(['2027-04-10'], $this->paymentDays());

        $subscription->update(['status' => SubscriptionStatus::Active, 'resume_on' => null]);
        $this->generateAt('2027-05-21 09:00:00');
        $this->assertSame(['2027-04-10'], $this->paymentDays(), 'The payment that fell while it was paused is not invented.');

        $this->generateAt('2027-06-10 09:00:00');
        $this->assertSame(['2027-04-10', '2027-06-10'], $this->paymentDays());
    }

    public function test_an_ended_subscription_makes_no_payments(): void
    {
        $subscription = $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        $subscription->update(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-04-01']);
        $this->generateAt('2027-05-12 09:00:00');

        $this->assertSame([], $this->paymentDays());
    }

    public function test_a_cancelled_subscription_is_charged_until_the_day_it_ends(): void
    {
        $subscription = $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $subscription->update(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-06-10']);

        $this->generateAt('2027-06-12 09:00:00');

        // The "ends on" day is the first day it no longer counts: no charge on it.
        $this->assertSame(['2027-04-10', '2027-05-10'], $this->paymentDays());
    }

    public function test_a_trial_gets_its_first_payment_on_the_day_it_starts_billing(): void
    {
        $this->travelTo('2027-04-20 12:00:00');
        $trial = $this->subscription([], null);
        $trial->update([
            'status' => SubscriptionStatus::Trial,
            'trial_ends_on' => '2027-05-01',
            'trial_cancel_by' => '2027-05-01',
            'trial_converts' => true,
            'cycle_start_date' => '2027-05-01',
            'next_payment_date' => '2027-05-01',
        ]);
        $this->record();

        $this->generateAt('2027-04-30 09:00:00');
        $this->assertSame([], $this->paymentDays(), 'A free trial is never charged.');

        // The lifecycle command has not made it Active yet: the first payment is still not lost.
        $this->generateAt('2027-05-01 00:05:00');
        $this->assertSame(['2027-05-01'], $this->paymentDays());

        $trial->update(['status' => SubscriptionStatus::Active]);
        $this->generateAt('2027-05-01 01:05:00');
        $this->assertSame(['2027-05-01'], $this->paymentDays());

        $this->generateAt('2027-06-01 09:00:00');
        $this->assertSame(['2027-05-01', '2027-06-01'], $this->paymentDays());
    }

    public function test_a_trial_that_just_stops_makes_no_payments(): void
    {
        $this->travelTo('2027-04-20 12:00:00');
        $trial = $this->subscription();
        $trial->update([
            'status' => SubscriptionStatus::Trial,
            'trial_ends_on' => '2027-05-01',
            'trial_cancel_by' => '2027-05-01',
            'trial_converts' => false,
            'cycle_start_date' => '2027-05-01',
            'next_payment_date' => '2027-05-01',
        ]);
        $this->record();

        $this->generateAt('2027-05-10 09:00:00');

        $this->assertSame([], $this->paymentDays());
    }

    public function test_a_subscription_that_is_renewed_by_hand_is_due_on_its_renew_by_date(): void
    {
        $this->monthlyOnThe10th(['renews_automatically' => false, 'next_payment_date' => '2027-04-10']);
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        $this->generateAt('2027-07-01 09:00:00');

        // One date, until someone renews it and moves the date.
        $this->assertSame(['2027-04-10'], $this->paymentDays());
    }

    public function test_the_expected_amount_is_the_price_valid_on_the_payments_day(): void
    {
        $subscription = $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        app(RecordPriceChange::class)->handle($subscription, new DateTimeImmutable('2027-05-01'), Money::parse('15.00', 'EUR'));

        $this->generateAt('2027-05-12 09:00:00');

        $payments = Payment::with('subscription.prices')->orderBy('due_on')->get();
        $this->assertSame(['2027-04-10', '2027-05-10'], $payments->map(fn ($p) => $p->due_on->format('Y-m-d'))->all());
        $this->assertSame([999, 1500], $payments->map(fn ($p) => $p->expected()->minor)->all());
    }

    public function test_switching_back_keeps_the_payments_and_stops_making_new_ones(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $this->generateAt('2027-04-10 09:00:00');
        Payment::query()->update(['status' => PaymentStatus::Paid, 'amount_minor' => 999, 'currency' => 'EUR']);

        $this->travelTo('2027-04-20 12:00:00');
        $this->backToProjected();
        $this->generateAt('2027-06-12 09:00:00');

        $this->assertSame(['2027-04-10'], $this->paymentDays());
        $this->assertSame(PaymentStatus::Paid, Payment::sole()->status);
    }

    public function test_switching_to_recorded_again_starts_from_that_day_and_does_not_fill_the_gap(): void
    {
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();
        $this->generateAt('2027-04-10 09:00:00');

        $this->travelTo('2027-04-20 12:00:00');
        $this->backToProjected();

        $this->travelTo('2027-07-01 12:00:00');
        $this->record();
        $this->assertSame('2027-07-01', $this->household->fresh()->recorded_since->format('Y-m-d'));

        $this->generateAt('2027-07-10 09:00:00');

        $this->assertSame(['2027-04-10', '2027-07-10'], $this->paymentDays());
    }

    public function test_it_only_looks_at_its_own_household(): void
    {
        $other = Household::factory()->create();
        $this->monthlyOnThe10th();
        $this->travelTo('2027-03-15 12:00:00');
        $this->record();

        $this->generateAt('2027-04-10 09:00:00');

        $this->assertSame(0, $other->payments()->count());
        $this->assertSame(1, $this->household->payments()->count());
    }

    public function test_the_command_is_scheduled_every_hour_after_the_lifecycle_command(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command, 'payments:generate-due') || str_contains($event->command, 'subscriptions:apply-lifecycle'));

        $this->assertCount(2, $events);
        $this->assertStringContainsString('subscriptions:apply-lifecycle', $events->first()->command);
        $this->assertSame('0 * * * *', $events->last()->expression);
        $this->assertTrue($events->last()->withoutOverlapping);
    }
}
