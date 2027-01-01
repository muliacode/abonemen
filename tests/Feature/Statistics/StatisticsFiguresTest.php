<?php

namespace Tests\Feature\Statistics;

use App\Enums\CycleUnit;
use App\Enums\StatisticsBasis;
use App\Enums\StatisticsDimension;
use App\Enums\StatisticsWindow;
use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Member;
use App\Models\PaymentMethod;
use App\Models\SubscriptionPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsStatistics;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * What the statistics count: which payments fall in which month, at which price, and for which Subscriptions (ADR 0032).
 */
class StatisticsFiguresTest extends TestCase
{
    use BuildsStatistics, BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today();
    }

    public function test_the_months_are_the_last_twelve_with_the_current_one_and_the_next_twelve(): void
    {
        $months = $this->figures()->months();

        $this->assertCount(24, $months);
        $this->assertSame('2025-07', $months[0]->first->format('Y-m'));
        $this->assertSame('2026-06', $months[11]->first->format('Y-m'));
        $this->assertTrue($months[11]->isCurrent);
        $this->assertFalse($months[11]->isAhead);
        $this->assertSame('2026-07', $months[12]->first->format('Y-m'));
        $this->assertTrue($months[12]->isAhead);
        $this->assertSame('2027-06', $months[23]->first->format('Y-m'));
        $this->assertCount(12, $this->figures()->months(StatisticsWindow::Past));
        $this->assertSame('2026-07', $this->figures()->months(StatisticsWindow::Next)[0]->first->format('Y-m'));
    }

    public function test_an_empty_household_has_nothing_to_count(): void
    {
        $figures = $this->figures();

        $this->assertSame([], $figures->currencies);
        $this->assertNull($figures->defaultView());
        $this->assertSame([], $figures->views());
        $this->assertSame(0, array_sum($this->byMonth($figures)));
    }

    public function test_a_monthly_subscription_is_charged_in_every_month(): void
    {
        $this->monthly();

        $figures = $this->figures();

        $this->assertSame(array_fill_keys(array_keys($this->byMonth($figures)), 10_00), $this->byMonth($figures));
        $this->assertSame(120_00, $figures->amount($figures->total(StatisticsWindow::Past), 'EUR')->minor);
        $this->assertSame(120_00, $figures->amount($figures->total(StatisticsWindow::Next), 'EUR')->minor);
    }

    public function test_a_yearly_subscription_is_charged_in_the_month_it_is_paid_not_spread(): void
    {
        $this->monthly(['cycle_unit' => CycleUnit::Year, 'price_minor' => 120_00, 'cycle_start_date' => '2025-09-10', 'next_payment_date' => '2026-09-10']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(120_00, $months['2025-09']);
        $this->assertSame(120_00, $months['2026-09']);
        $this->assertSame(240_00, array_sum($months));
    }

    public function test_a_weekly_subscription_counts_each_payment(): void
    {
        // Paid on Mondays from 5 January 2026: June 2026 has the 1st, 8th, 15th, 22nd and 29th.
        $this->monthly(['cycle_unit' => CycleUnit::Week, 'price_minor' => 2_00, 'cycle_start_date' => '2026-01-05', 'next_payment_date' => '2026-06-22']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(5 * 2_00, $months['2026-06']);
        $this->assertSame(4 * 2_00, $months['2026-07']);
        $this->assertSame(0, $months['2025-12']);
    }

    public function test_cost_is_split_by_category_member_and_payment_method(): void
    {
        $streaming = Category::factory()->create(['household_id' => $this->household->id, 'name' => 'Streaming']);
        $music = Category::factory()->create(['household_id' => $this->household->id, 'name' => 'Music']);
        $partner = Member::factory()->create(['household_id' => $this->household->id, 'name' => 'Sam', 'nickname' => null]);
        $visa = PaymentMethod::factory()->create(['household_id' => $this->household->id, 'name' => 'Visa 42']);

        $this->monthly(['price_minor' => 10_00, 'category_id' => $streaming->id, 'payment_method_id' => $visa->id]);
        $this->monthly(['price_minor' => 5_00, 'category_id' => $streaming->id, 'holder_id' => $partner->id]);
        $this->monthly(['price_minor' => 2_50, 'category_id' => $music->id, 'holder_id' => $partner->id]);

        $figures = $this->figures();

        $this->assertSame(['Streaming' => 180_00, 'Music' => 30_00], $this->breakdown($figures, StatisticsDimension::Category));
        $this->assertEquals(['Sam' => 90_00, $this->memberOf($this->owner)->label() => 120_00], $this->breakdown($figures, StatisticsDimension::Member));
        $this->assertSame([$this->memberOf($this->owner)->label(), 'Sam'], array_keys($this->breakdown($figures, StatisticsDimension::Member)));
        $this->assertEquals(['No payment method' => 90_00, 'Visa 42' => 120_00], $this->breakdown($figures, StatisticsDimension::PaymentMethod));
        // Biggest first.
        $this->assertSame(['Visa 42', 'No payment method'], array_keys($this->breakdown($figures, StatisticsDimension::PaymentMethod)));
    }

    public function test_a_breakdown_is_cut_short_with_the_rest_folded_into_one_row(): void
    {
        foreach (range(1, 15) as $n) {
            $this->monthly(['price_minor' => $n * 1_00, 'category_id' => Category::factory()->create(['household_id' => $this->household->id, 'name' => "Category {$n}"])->id]);
        }

        $rows = $this->figures()->breakdown(StatisticsDimension::Category, StatisticsWindow::Past, 'EUR');

        $this->assertCount(12, $rows);
        $this->assertSame('Category 15', $rows[0]->label);
        $this->assertTrue($rows[11]->isRest);
        $this->assertSame('Others (4)', $rows[11]->label);
        // The four smallest: 1 + 2 + 3 + 4 = 10 EUR a month, for twelve months.
        $this->assertSame(10 * 100 * 12, $rows[11]->cost->byCurrency['EUR']);
    }

    public function test_a_price_change_inside_the_year_applies_from_its_day(): void
    {
        $subscription = $this->monthly();
        SubscriptionPrice::create(['household_id' => $this->household->id, 'subscription_id' => $subscription->id, 'effective_from' => '2026-03-05', 'price_minor' => 12_00, 'currency' => 'EUR']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-02']);
        $this->assertSame(12_00, $months['2026-03']);
        $this->assertSame(12_00, $months['2027-06']);
    }

    public function test_a_price_change_that_switches_the_currency_moves_the_cost_to_the_other_currency(): void
    {
        $subscription = $this->monthly();
        SubscriptionPrice::create(['household_id' => $this->household->id, 'subscription_id' => $subscription->id, 'effective_from' => '2026-01-01', 'price_minor' => 11_00, 'currency' => 'USD']);

        $figures = $this->figures();

        $this->assertSame(['EUR', 'USD'], $figures->currencies);
        $this->assertSame(10_00, $this->byMonth($figures, 'EUR')['2025-12']);
        $this->assertSame(0, $this->byMonth($figures, 'EUR')['2026-01']);
        $this->assertSame(11_00, $this->byMonth($figures, 'USD')['2026-01']);
        $this->assertSame(0, $this->byMonth($figures, 'USD')['2025-12']);
    }

    public function test_a_cancelled_subscription_is_charged_only_before_its_ends_on_day(): void
    {
        // Paid on the 5th; it ends on 5 September, the first day it no longer counts, so the payment of that day is not charged.
        $this->monthly(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-09-05']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-08']);
        $this->assertSame(0, $months['2026-09']);
        $this->assertSame(0, $months['2026-10']);

        $this->monthly(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2026-09-06', 'price_minor' => 1_00]);

        $this->assertSame(1_00, $this->byMonth($this->figures())['2026-09']);
    }

    public function test_an_ended_subscription_keeps_what_it_cost_before_the_day_it_ended(): void
    {
        $this->monthly(['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-03-10']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2025-07']);
        $this->assertSame(10_00, $months['2026-03']);
        $this->assertSame(0, $months['2026-04']);
        $this->assertSame(0, $months['2026-07']);
    }

    public function test_an_ended_subscription_that_never_charged_counts_nothing(): void
    {
        // A trial that just stopped ended on the day its free period did: nothing was ever charged.
        $this->trial('2026-05-01', converts: false, attributes: ['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-05-01']);

        $this->assertSame([], $this->figures()->currencies);
    }

    public function test_a_paused_subscription_is_counted_until_today_and_again_from_its_resume_day(): void
    {
        // Today is 15 June. It resumes on 20 August: the payments of 5 July and 5 August fall while it is paused.
        $this->monthly(['status' => SubscriptionStatus::Paused, 'resume_on' => '2026-08-20']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-06']);
        $this->assertSame(0, $months['2026-07']);
        $this->assertSame(0, $months['2026-08']);
        $this->assertSame(10_00, $months['2026-09']);
    }

    public function test_a_trial_that_will_convert_is_charged_from_the_day_its_free_period_ends(): void
    {
        $this->trial('2026-08-01');

        $months = $this->byMonth($this->figures());

        $this->assertSame(0, $months['2026-07']);
        $this->assertSame(collect($months)->filter(fn ($minor, $month) => $month >= '2026-08')->count(), collect($months)->filter(fn ($minor, $month) => $minor > 0)->count());
        $this->assertSame(0, $months['2026-06']);
    }

    public function test_a_trial_that_just_stops_is_never_charged(): void
    {
        $this->trial('2026-08-01', converts: false);

        $this->assertSame([], $this->figures()->currencies);
    }

    public function test_a_subscription_renewed_by_hand_is_counted_once_on_its_renew_by_date(): void
    {
        $this->monthly(['renews_automatically' => false, 'next_payment_date' => '2026-09-12']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-09']);
        $this->assertSame(10_00, array_sum($months));
    }

    public function test_the_first_and_last_day_of_the_range_belong_to_their_months(): void
    {
        // Paid on the 1st: the first day of July 2025 is in the range, and so is the last day of June 2027.
        $this->monthly(['cycle_start_date' => '2025-07-01']);
        $this->monthly(['cycle_start_date' => '2025-06-30', 'price_minor' => 1_00]);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00 + 1_00, $months['2025-07']);
        $this->assertSame(10_00 + 1_00, $months['2027-06']);
        $this->assertArrayNotHasKey('2025-06', $months);
        $this->assertArrayNotHasKey('2027-07', $months);
    }

    public function test_a_payment_on_the_last_day_of_a_month_stays_in_that_month(): void
    {
        $this->monthly(['cycle_start_date' => '2025-01-31', 'next_payment_date' => '2026-06-30']);

        $months = $this->byMonth($this->figures());

        // A cycle from the 31st falls on the last day of shorter months, and every month has one payment.
        $this->assertSame(array_fill_keys(array_keys($months), 10_00), $months);
    }

    public function test_the_current_month_is_the_one_of_the_households_own_day(): void
    {
        $this->monthly();

        // 23:30 in Amsterdam on 30 June is 21:30 UTC.
        $this->travelTo('2026-06-30 21:30:00');
        $this->assertSame('2026-06', collect($this->figures()->months())->first(fn ($month) => $month->isCurrent)->first->format('Y-m'));

        // One hour later it is 1 July there.
        $this->travelTo('2026-06-30 22:30:00');
        $this->assertSame('2026-07', collect($this->figures()->months())->first(fn ($month) => $month->isCurrent)->first->format('Y-m'));
    }

    public function test_a_month_is_calculated_in_projected_mode_even_after_payments_were_recorded(): void
    {
        $this->monthly();
        $this->household->update(['tracking_mode' => 'projected', 'recorded_since' => '2026-05-20']);

        foreach ($this->figures()->months() as $month) {
            $this->assertSame(StatisticsBasis::Calculated, $month->basis);
        }

        $this->assertNull($this->figures()->recordedSince);
    }

    public function test_the_same_query_count_whatever_the_number_of_subscriptions(): void
    {
        $this->monthly();
        $this->figures();

        \DB::enableQueryLog();
        $this->figures();
        $few = count(\DB::getQueryLog());

        foreach (range(1, 20) as $n) {
            $this->monthly(['category_id' => Category::factory()->create(['household_id' => $this->household->id])->id]);
        }

        \DB::flushQueryLog();
        $this->figures();

        $this->assertSame($few, count(\DB::getQueryLog()));
    }
}
