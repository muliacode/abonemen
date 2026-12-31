<?php

namespace Tests\Feature\Dashboard;

use App\Data\DashboardFigures;
use App\Enums\CycleUnit;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Support\SubscriptionTotals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The figures of the dashboard, worked out from Subscriptions and a day, never from the clock: the Monthly equivalent,
 * what is Due this month, what is coming up, per currency and never converted.
 */
class SubscriptionTotalsTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today = CarbonImmutable::parse('2026-06-15');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function add(string $price, array $attributes = []): Subscription
    {
        $start = $attributes['cycle_start_date'] ?? '2026-06-20';

        return $this->subscription([
            'price_minor' => (int) round((float) $price * 100),
            'cycle_start_date' => $start,
            'next_payment_date' => $attributes['next_payment_date'] ?? $start,
            ...$attributes,
        ]);
    }

    private function figures(?CarbonImmutable $today = null): DashboardFigures
    {
        return app(SubscriptionTotals::class)->of(Subscription::query()->with('prices')->get(), $today ?? $this->today);
    }

    /**
     * @return array<string, array{int, int}> currency => [monthly equivalent, due this month], in minor units
     */
    private function totals(?CarbonImmutable $today = null): array
    {
        $totals = [];

        foreach ($this->figures($today)->totals as $total) {
            $totals[$total->currency] = [$total->monthlyEquivalent->minor, $total->dueThisMonth->minor];
        }

        return $totals;
    }

    public function test_nothing_gives_no_figures(): void
    {
        $figures = $this->figures();

        $this->assertSame([], $figures->totals);
        $this->assertSame([], $figures->comingUp);
    }

    public function test_every_cycle_is_spread_to_a_cost_per_month(): void
    {
        $this->add('10.00'); // monthly
        $this->add('120.00', ['cycle_unit' => CycleUnit::Year]); // 10.00
        $this->add('5.00', ['cycle_unit' => CycleUnit::Week]); // 5 * 52/12 = 21.67
        $this->add('1.00', ['cycle_unit' => CycleUnit::Day]); // 365/12 = 30.42
        $this->add('30.00', ['cycle_count' => 3]); // every 3 months: 10.00

        $this->assertSame(1000 + 1000 + 2167 + 3042 + 1000, $this->totals()['EUR'][0]);
    }

    public function test_active_and_cancelled_count_while_paused_ended_and_trials_do_not(): void
    {
        $this->add('10.00');
        $this->add('20.00', ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-16']);
        $this->add('40.00', ['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-15']); // ended today: no longer counts
        $this->add('80.00', ['status' => SubscriptionStatus::Paused, 'resume_on' => '2026-07-01']);
        $this->add('160.00', ['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-05-01']);
        $this->add('320.00', ['status' => SubscriptionStatus::Trial]);

        $this->assertSame(3000, $this->totals()['EUR'][0]);
    }

    public function test_totals_are_grouped_per_currency_and_never_converted(): void
    {
        $this->add('10.00');
        $this->add('15.00', ['currency' => 'USD']);
        $this->add('100.00', ['currency' => 'USD', 'cycle_unit' => CycleUnit::Year]);

        $figures = $this->figures();

        $this->assertSame(['EUR', 'USD'], array_map(fn ($total) => $total->currency, $figures->totals));
        $this->assertSame(['EUR' => [1000, 1000], 'USD' => [1500 + 833, 1500 + 10000]], $this->totals());
    }

    public function test_the_price_valid_today_is_the_one_that_counts_and_a_later_one_waits_for_its_day(): void
    {
        $subscription = $this->add('10.00', ['cycle_start_date' => '2026-01-20', 'next_payment_date' => '2026-06-20']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-06-16', 'price_minor' => 1500, 'currency' => 'EUR']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-06-15', 'price_minor' => 1200, 'currency' => 'EUR']);

        // Today's price (12.00) is the monthly equivalent; the payment on the 20th is charged at the price then valid (15.00).
        $this->assertSame([1200, 1500], $this->totals()['EUR']);
    }

    public function test_a_price_change_that_switches_the_currency_moves_the_figure_to_the_other_currency(): void
    {
        $subscription = $this->add('10.00', ['cycle_start_date' => '2026-01-20', 'next_payment_date' => '2026-06-20']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-06-18', 'price_minor' => 1100, 'currency' => 'USD']);

        // Today it is still 10.00 EUR a month; what is charged this month, on the 20th, is 11.00 USD.
        $this->assertSame(['EUR' => [1000, 0], 'USD' => [0, 1100]], $this->totals());
    }

    public function test_due_this_month_is_what_is_charged_in_the_calendar_month_not_a_twelfth(): void
    {
        $this->add('120.00', ['cycle_unit' => CycleUnit::Year, 'cycle_start_date' => '2025-06-28', 'next_payment_date' => '2026-06-28']);
        $this->add('240.00', ['cycle_unit' => CycleUnit::Year, 'cycle_start_date' => '2025-09-10', 'next_payment_date' => '2026-09-10']);

        $this->assertSame([3000, 12000], $this->totals()['EUR']);
    }

    public function test_due_this_month_counts_a_payment_already_made_this_month_and_every_weekly_payment(): void
    {
        $this->add('10.00', ['cycle_start_date' => '2026-06-02', 'next_payment_date' => '2026-07-02']); // the 2nd, already paid
        $this->add('2.00', ['cycle_unit' => CycleUnit::Week, 'cycle_start_date' => '2026-06-01', 'next_payment_date' => '2026-06-22']); // 1, 8, 15, 22, 29

        $this->assertSame(1000 + 5 * 200, $this->totals()['EUR'][1]);
    }

    public function test_a_payment_on_the_first_and_on_the_last_day_of_the_month_both_fall_in_it(): void
    {
        $this->add('1.00', ['cycle_start_date' => '2026-06-01', 'next_payment_date' => '2026-07-01', 'cycle_unit' => CycleUnit::Month, 'cycle_count' => 29]);
        $this->add('2.00', ['cycle_start_date' => '2026-05-31', 'next_payment_date' => '2026-06-30']);

        $this->assertSame(100 + 200, $this->totals()['EUR'][1]);
    }

    public function test_a_cancelled_subscription_is_only_charged_on_days_before_it_ends(): void
    {
        $this->add('10.00', ['cycle_start_date' => '2026-06-10', 'next_payment_date' => '2026-07-10', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-20']); // 10th: charged
        $this->add('20.00', ['cycle_start_date' => '2026-06-25', 'next_payment_date' => '2026-06-25', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-25']); // ends the day it would be charged

        $this->assertSame([3000, 1000], $this->totals()['EUR']);
    }

    public function test_a_subscription_that_does_not_renew_by_itself_is_due_only_on_its_renew_by_date(): void
    {
        $this->add('30.00', ['renews_automatically' => false, 'cycle_start_date' => '2026-03-10', 'next_payment_date' => '2026-06-25']);
        $this->add('40.00', ['renews_automatically' => false, 'cycle_start_date' => '2026-03-10', 'next_payment_date' => '2026-05-10']); // passed last month

        $this->assertSame(3000, $this->totals()['EUR'][1]);
    }

    public function test_a_payment_is_not_due_before_the_cycle_starts(): void
    {
        $this->add('10.00', ['cycle_start_date' => '2026-07-05', 'next_payment_date' => '2026-07-05']);

        $this->assertSame([1000, 0], $this->totals()['EUR']);
    }

    public function test_coming_up_lists_each_subscription_once_in_date_order_within_thirty_days(): void
    {
        $this->add('1.00', ['name' => 'Today', 'cycle_start_date' => '2026-06-15', 'next_payment_date' => '2026-06-15']);
        $this->add('2.00', ['name' => 'Later', 'cycle_start_date' => '2026-07-14', 'next_payment_date' => '2026-07-14']); // day 30, counting today: still in
        $this->add('3.00', ['name' => 'Too far', 'cycle_start_date' => '2026-07-15', 'next_payment_date' => '2026-07-15']); // day 31
        $this->add('4.00', ['name' => 'Soon', 'cycle_unit' => CycleUnit::Week, 'cycle_start_date' => '2026-06-02', 'next_payment_date' => '2026-06-16']);

        $this->assertSame(
            [['Today', '2026-06-15'], ['Soon', '2026-06-16'], ['Later', '2026-07-14']],
            array_map(fn ($payment) => [$payment->subscription->name, $payment->date->format('Y-m-d')], $this->figures()->comingUp),
        );
    }

    public function test_coming_up_leaves_out_what_will_not_be_charged(): void
    {
        $this->add('1.00', ['name' => 'Paused', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2026-08-01']);
        $this->add('1.00', ['name' => 'Ended', 'status' => SubscriptionStatus::Ended, 'ends_on' => '2026-05-01']);
        $this->add('1.00', ['name' => 'Trial', 'status' => SubscriptionStatus::Trial]);
        $this->add('1.00', ['name' => 'Cancelled first', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-20']); // pays on the 20th? no: ends that day
        $this->add('1.00', ['name' => 'Cancelled after', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-06-21']);
        $this->add('1.00', ['name' => 'Passed', 'renews_automatically' => false, 'cycle_start_date' => '2026-03-10', 'next_payment_date' => '2026-06-10']);

        $this->assertSame(['Cancelled after'], array_map(fn ($payment) => $payment->subscription->name, $this->figures()->comingUp));
    }

    public function test_coming_up_shows_the_price_valid_on_the_payment_day(): void
    {
        $subscription = $this->add('10.00', ['cycle_start_date' => '2026-01-20', 'next_payment_date' => '2026-06-20']);
        $subscription->prices()->create(['household_id' => $subscription->household_id, 'effective_from' => '2026-06-18', 'price_minor' => 1100, 'currency' => 'USD']);

        $payment = $this->figures()->comingUp[0];

        $this->assertSame([1100, 'USD'], [$payment->price->minor, $payment->price->currency]);
    }

    public function test_a_monthly_payment_on_the_31st_falls_on_the_last_day_of_a_short_month(): void
    {
        $this->add('10.00', ['name' => 'Rent', 'cycle_start_date' => '2026-01-31', 'next_payment_date' => '2026-06-30']);

        $this->assertSame('2026-06-30', $this->figures()->comingUp[0]->date->format('Y-m-d'));
    }

    public function test_the_day_is_a_calendar_day_whatever_time_zone_it_comes_in(): void
    {
        $this->add('7.00', ['cycle_start_date' => '2026-06-15', 'next_payment_date' => '2026-06-15']);
        $this->add('9.00', ['cycle_start_date' => '2026-07-14', 'next_payment_date' => '2026-07-14']);

        $figures = $this->figures(CarbonImmutable::parse('2026-06-15 00:30', 'Pacific/Auckland'));

        $this->assertSame(2, count($figures->comingUp));
        $this->assertSame([1600, 700], [$figures->totals[0]->monthlyEquivalent->minor, $figures->totals[0]->dueThisMonth->minor]);
    }
}
