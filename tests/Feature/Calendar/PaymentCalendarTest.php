<?php

namespace Tests\Feature\Calendar;

use App\Data\CalendarMonth;
use App\Enums\CalendarMarkerKind;
use App\Enums\CycleUnit;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\WeekStart;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\PaymentCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Which payments and notes fall on which day of a month. The page only prints what this returns.
 */
class PaymentCalendarTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    /**
     * Ask for a month, with every Subscription and stored Payment of the Household.
     */
    private function month(string $month, string $today = '2026-06-15', WeekStart $weekStart = WeekStart::Monday, ?string $recordedSince = null): CalendarMonth
    {
        return app(PaymentCalendar::class)->month(
            Subscription::query()->with('prices')->get(),
            Payment::query()->whereBetween('due_on', [$month.'-01', $month.'-31'])->get(),
            CarbonImmutable::parse($month.'-01'),
            CarbonImmutable::parse($today),
            $weekStart,
            $recordedSince === null ? null : CarbonImmutable::parse($recordedSince),
        );
    }

    /**
     * The days of the month a name is charged on, as day numbers.
     *
     * @return list<int>
     */
    private function daysOf(CalendarMonth $month, string $name): array
    {
        $days = [];

        foreach ($month->busyDays() as $day) {
            foreach ($day->payments as $payment) {
                if ($payment->subscription->name === $name) {
                    $days[] = (int) $day->date->format('j');
                }
            }
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function add(string $name, string $start, array $attributes = []): Subscription
    {
        return $this->subscription(['name' => $name, 'cycle_start_date' => $start, 'next_payment_date' => $start, 'price_minor' => 1000, ...$attributes]);
    }

    public function test_a_monthly_payment_falls_on_its_day_once(): void
    {
        $this->add('Netflix', '2026-01-15');

        $this->assertSame([15], $this->daysOf($this->month('2026-06'), 'Netflix'));
    }

    public function test_payments_on_the_first_and_the_last_day_of_the_month_are_both_shown(): void
    {
        $this->add('First', '2026-05-01');
        $this->add('Last', '2026-05-30', ['cycle_count' => 1]);
        $this->add('Weekly', '2026-05-04', ['cycle_unit' => CycleUnit::Week]);

        $june = $this->month('2026-06');

        $this->assertSame([1], $this->daysOf($june, 'First'));
        $this->assertSame([30], $this->daysOf($june, 'Last'));
        $this->assertSame([1, 8, 15, 22, 29], $this->daysOf($june, 'Weekly'));
        $this->assertSame([6, 13, 20, 27], $this->daysOf($this->month('2026-07'), 'Weekly'));
    }

    public function test_a_payment_on_the_31st_falls_on_the_last_day_of_a_shorter_month_and_returns_to_the_31st(): void
    {
        $this->add('Rent', '2026-01-31');

        $this->assertSame([28], $this->daysOf($this->month('2026-02'), 'Rent'));
        $this->assertSame([31], $this->daysOf($this->month('2026-03'), 'Rent'));
        $this->assertSame([30], $this->daysOf($this->month('2026-04'), 'Rent'));
        $this->assertSame([29], $this->daysOf($this->month('2028-02'), 'Rent'));
    }

    public function test_a_yearly_payment_from_29_february_falls_on_28_february_in_a_common_year(): void
    {
        $this->add('Domain', '2024-02-29', ['cycle_unit' => CycleUnit::Year]);

        $this->assertSame([28], $this->daysOf($this->month('2026-02'), 'Domain'));
        $this->assertSame([29], $this->daysOf($this->month('2028-02'), 'Domain'));
        $this->assertSame([], $this->daysOf($this->month('2026-03'), 'Domain'));
    }

    public function test_a_daily_cycle_is_on_every_day_and_every_other_week_is_on_alternate_weeks(): void
    {
        $this->add('Daily', '2026-05-20', ['cycle_unit' => CycleUnit::Day]);
        $this->add('Fortnightly', '2026-06-02', ['cycle_unit' => CycleUnit::Week, 'cycle_count' => 2]);

        $june = $this->month('2026-06');

        $this->assertSame(range(1, 30), $this->daysOf($june, 'Daily'));
        $this->assertSame([2, 16, 30], $this->daysOf($june, 'Fortnightly'));
    }

    public function test_a_subscription_is_not_charged_before_it_began(): void
    {
        $this->add('New', '2026-06-20');

        $this->assertSame([], $this->daysOf($this->month('2026-05'), 'New'));
        $this->assertSame([20], $this->daysOf($this->month('2026-06'), 'New'));
    }

    public function test_a_cancelled_subscription_is_charged_only_before_its_ends_on_day(): void
    {
        $this->add('Until the 16th', '2026-01-15', ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-16']);
        $this->add('Until the 15th', '2026-01-15', ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-15']);

        $june = $this->month('2026-06');

        $this->assertSame([15], $this->daysOf($june, 'Until the 16th'));
        $this->assertSame([], $this->daysOf($june, 'Until the 15th'));
        $this->assertSame([], $this->daysOf($this->month('2026-07'), 'Until the 16th'));
    }

    public function test_paused_and_ended_subscriptions_are_not_charged(): void
    {
        $this->add('Paused', '2026-01-15', ['status' => SubscriptionStatus::Paused, 'resume_on' => '2026-08-01']);
        $this->add('Ended', '2026-01-15', ['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-05-01']);

        $june = $this->month('2026-06');

        $this->assertSame([], $june->busyDays());
    }

    public function test_a_subscription_renewed_by_hand_is_on_its_renew_by_date_only(): void
    {
        $this->add('Passport', '2025-06-20', ['renews_automatically' => false, 'next_payment_date' => '2026-06-20']);

        $this->assertSame([20], $this->daysOf($this->month('2026-06'), 'Passport'));
        $this->assertSame([], $this->daysOf($this->month('2026-07'), 'Passport'));
    }

    public function test_a_price_change_and_a_second_currency_keep_their_own_amounts(): void
    {
        $subscription = $this->add('Cloud', '2026-01-10', ['price_minor' => 1000]);
        $subscription->prices()->create(['household_id' => $this->household->id, 'effective_from' => '2026-06-01', 'price_minor' => 1200, 'currency' => 'USD']);
        $this->add('Music', '2026-01-10', ['price_minor' => 499]);

        $day = $this->month('2026-06')->busyDays()[0];
        $this->assertSame(10, (int) $day->date->format('j'));

        $amounts = array_map(fn ($money) => $money->minor.' '.$money->currency, $day->totals());
        $this->assertSame(['499 EUR', '1200 USD'], $amounts, 'One sum for each currency, never converted.');
        $this->assertSame(2, $day->chargedCount());

        $monthTotals = array_map(fn ($money) => $money->minor.' '.$money->currency, $this->month('2026-06')->totals());
        $this->assertSame(['499 EUR', '1200 USD'], $monthTotals);

        $before = $this->month('2026-05')->busyDays()[0];
        $this->assertSame(['1499 EUR'], array_map(fn ($money) => $money->minor.' '.$money->currency, $before->totals()), 'Earlier payments keep the earlier price.');
    }

    public function test_the_weeks_start_on_the_chosen_day(): void
    {
        // 1 June 2026 is a Monday and 30 June a Tuesday.
        $monday = $this->month('2026-06', weekStart: WeekStart::Monday);
        $sunday = $this->month('2026-06', weekStart: WeekStart::Sunday);
        $saturday = $this->month('2026-06', weekStart: WeekStart::Saturday);

        $this->assertSame('2026-06-01', $monday->weeks[0][0]->date->format('Y-m-d'));
        $this->assertSame('2026-07-05', $monday->weeks[4][6]->date->format('Y-m-d'));
        $this->assertCount(5, $monday->weeks);

        $this->assertSame('2026-05-31', $sunday->weeks[0][0]->date->format('Y-m-d'));
        $this->assertSame('2026-07-04', $sunday->weeks[4][6]->date->format('Y-m-d'));

        $this->assertSame('2026-05-30', $saturday->weeks[0][0]->date->format('Y-m-d'));
        $this->assertSame('2026-07-03', $saturday->weeks[4][6]->date->format('Y-m-d'));

        foreach ([$monday, $sunday, $saturday] as $month) {
            $this->assertSame(30, count(array_filter(array_merge(...$month->weeks), fn ($day) => $day->inMonth)));
        }
    }

    public function test_a_month_that_fits_exactly_four_weeks_and_one_that_needs_six_are_laid_out_whole(): void
    {
        // February 2027 starts on a Monday and has 28 days; August 2026 starts on a Saturday and has 31.
        $this->assertCount(4, $this->month('2027-02', weekStart: WeekStart::Monday)->weeks);
        $this->assertCount(6, $this->month('2026-08', weekStart: WeekStart::Monday)->weeks);
    }

    public function test_only_today_is_marked(): void
    {
        $days = array_filter(array_merge(...$this->month('2026-06', today: '2026-06-15')->weeks), fn ($day) => $day->isToday);

        $this->assertCount(1, $days);
        $this->assertSame('2026-06-15', array_values($days)[0]->date->format('Y-m-d'));
        $this->assertCount(0, array_filter(array_merge(...$this->month('2026-07', today: '2026-06-15')->weeks), fn ($day) => $day->isToday));
    }

    public function test_a_trial_that_starts_billing_is_a_note_and_not_a_payment(): void
    {
        $this->subscription([
            'name' => 'Streamer',
            'price_minor' => 999,
            'status' => SubscriptionStatus::Trial,
            'trial_ends_on' => '2026-06-20',
            'trial_cancel_by' => '2026-06-18',
            'trial_converts' => true,
            'cycle_start_date' => '2026-06-20',
            'next_payment_date' => '2026-06-20',
        ]);

        $june = $this->month('2026-06');

        $this->assertSame([], $this->daysOf($june, 'Streamer'));
        $this->assertSame([], $june->totals(), 'A trial is never part of a total.');

        $notes = [];
        foreach ($june->busyDays() as $day) {
            foreach ($day->markers as $marker) {
                $notes[(int) $day->date->format('j')] = $marker->kind;
            }
        }

        $this->assertSame([18 => CalendarMarkerKind::TrialCancelBy, 20 => CalendarMarkerKind::TrialStartsBilling], $notes);
    }

    public function test_a_minimum_term_end_is_a_note(): void
    {
        $this->add('Gym', '2026-01-05', ['commitment_ends_on' => '2026-06-25']);

        $day = $this->month('2026-06')->busyDays();
        $notes = array_merge(...array_map(fn ($day) => array_map(fn ($marker) => $marker->kind, $day->markers), $day));

        $this->assertSame([CalendarMarkerKind::MinimumTermEnds], $notes);
        $this->assertSame([], array_filter($this->month('2026-07')->busyDays(), fn ($day) => $day->markers !== []), 'Only the month it falls in.');
    }

    public function test_a_last_day_to_cancel_that_has_passed_is_not_shown(): void
    {
        $this->add('Gym', '2026-01-05', ['commitment_ends_on' => '2026-06-10']);

        $notes = fn (string $today) => array_filter($this->month('2026-06', today: $today)->busyDays(), fn ($day) => $day->markers !== []);

        $this->assertCount(1, $notes('2026-06-05'), 'Still ahead.');
        $this->assertCount(1, $notes('2026-06-10'), 'The day itself is still in time.');
        $this->assertSame([], $notes('2026-06-11'));
        $this->assertSame([], $notes('2026-07-01'), 'A month that is over shows none.');
    }

    public function test_a_stored_payment_shows_its_state_and_what_was_really_charged(): void
    {
        $paid = $this->add('Paid one', '2026-01-10', ['price_minor' => 1000]);
        $skipped = $this->add('Skipped one', '2026-01-11', ['price_minor' => 1000]);
        $due = $this->add('Due one', '2026-01-12', ['price_minor' => 1000]);

        Payment::factory()->paid(1050)->create(['subscription_id' => $paid->id, 'due_on' => '2026-06-10']);
        Payment::factory()->skipped()->create(['subscription_id' => $skipped->id, 'due_on' => '2026-06-11']);
        Payment::factory()->create(['subscription_id' => $due->id, 'due_on' => '2026-06-12']);

        $june = $this->month('2026-06', today: '2026-06-15', recordedSince: '2026-06-01');
        $payments = [];

        foreach ($june->busyDays() as $day) {
            foreach ($day->payments as $payment) {
                $payments[$payment->subscription->name] = [$payment->status, $payment->amount?->minor, $payment->overdue];
            }
        }

        $this->assertSame([
            'Paid one' => [PaymentStatus::Paid, 1050, false],
            'Skipped one' => [PaymentStatus::Skipped, null, false],
            'Due one' => [PaymentStatus::Due, 1000, true],
        ], $payments);

        $this->assertSame(['2050 EUR'], array_map(fn ($money) => $money->minor.' '.$money->currency, $june->totals()), 'A skipped payment is not charged.');
    }

    public function test_a_payment_due_today_is_not_overdue(): void
    {
        $due = $this->add('Due today', '2026-01-15');
        Payment::factory()->create(['subscription_id' => $due->id, 'due_on' => '2026-06-15']);

        $payment = $this->month('2026-06', today: '2026-06-15', recordedSince: '2026-06-01')->busyDays()[0]->payments[0];

        $this->assertSame(PaymentStatus::Due, $payment->status);
        $this->assertFalse($payment->overdue);
    }

    public function test_in_recorded_mode_a_day_with_no_stored_payment_up_to_today_shows_none_and_the_future_is_calculated(): void
    {
        $this->add('Monthly', '2026-01-10');
        $this->add('Weekly', '2026-06-01', ['cycle_unit' => CycleUnit::Week]);

        $recorded = $this->month('2026-06', today: '2026-06-15', recordedSince: '2026-06-12');
        $projected = $this->month('2026-06', today: '2026-06-15');

        $this->assertSame([10], $this->daysOf($projected, 'Monthly'));
        $this->assertSame([10], $this->daysOf($recorded, 'Monthly'), 'Before the switch it is still calculated.');
        $this->assertSame([1, 8, 15, 22, 29], $this->daysOf($projected, 'Weekly'));
        $this->assertSame([1, 8, 22, 29], $this->daysOf($recorded, 'Weekly'), 'From the switch to today only stored payments count; the 15th has none stored.');
    }

    public function test_stored_payments_of_a_household_that_went_back_to_projected_are_still_shown(): void
    {
        $subscription = $this->add('Kept', '2026-01-10');
        Payment::factory()->paid(1100)->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-10']);

        $day = $this->month('2026-06')->busyDays()[0];

        $this->assertCount(1, $day->payments, 'The stored payment replaces the calculated one, it does not add to it.');
        $this->assertSame(1100, $day->payments[0]->amount->minor);
    }

    public function test_what_falls_on_a_day_is_in_order_of_name(): void
    {
        $this->add('banana', '2026-01-10');
        $this->add('Apple', '2026-01-10');
        $this->add('cherry', '2026-01-10');

        $names = array_map(fn ($payment) => $payment->subscription->name, $this->month('2026-06')->busyDays()[0]->payments);

        $this->assertSame(['Apple', 'banana', 'cherry'], $names);
    }
}
