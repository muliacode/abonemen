<?php

namespace Tests\Feature\Statistics;

use App\Enums\StatisticsBasis;
use App\Enums\StatisticsWindow;
use App\Enums\TrackingMode;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsStatistics;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * Recorded mode: from the day recording began up to today the stored Payments are the figures, everything else is calculated, and a
 * month that holds both says so (ADR 0004, 0019, 0032).
 */
class RecordedStatisticsTest extends TestCase
{
    use BuildsStatistics, BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->today();
        // Recording began on Wednesday 20 May 2026, and today is Monday 15 June.
        $this->household->update(['tracking_mode' => TrackingMode::Recorded, 'recorded_since' => '2026-05-20', 'payments_through' => '2026-06-14']);
    }

    private function basisOf(string $month): StatisticsBasis
    {
        return collect($this->figures()->months())->first(fn ($candidate) => $candidate->first->format('Y-m') === $month)->basis;
    }

    public function test_months_are_labelled_calculated_recorded_or_both(): void
    {
        $this->monthly();

        $this->assertSame(StatisticsBasis::Calculated, $this->basisOf('2026-04'));
        // 1 to 19 May is calculated, 20 to 31 May is recorded.
        $this->assertSame(StatisticsBasis::Mixed, $this->basisOf('2026-05'));
        // 1 to 15 June is recorded, 16 to 30 June is still to come.
        $this->assertSame(StatisticsBasis::Mixed, $this->basisOf('2026-06'));
        $this->assertSame(StatisticsBasis::Calculated, $this->basisOf('2026-07'));
        $this->assertSame(StatisticsBasis::Mixed, $this->figures()->basis(StatisticsWindow::Past));
        $this->assertSame(StatisticsBasis::Calculated, $this->figures()->basis(StatisticsWindow::Next));
    }

    public function test_a_month_wholly_after_the_first_recorded_day_and_before_today_is_recorded(): void
    {
        $this->monthly();
        $this->household->update(['recorded_since' => '2026-03-10']);

        $this->assertSame(StatisticsBasis::Mixed, $this->basisOf('2026-03'));
        $this->assertSame(StatisticsBasis::Recorded, $this->basisOf('2026-04'));
        $this->assertSame(StatisticsBasis::Recorded, $this->basisOf('2026-05'));
        $this->assertSame(StatisticsBasis::Mixed, $this->basisOf('2026-06'));
        $this->assertSame(StatisticsBasis::Recorded, $this->figures()->months()[9]->basis);
    }

    public function test_recording_that_began_on_the_first_of_a_month_does_not_mix_that_month(): void
    {
        $this->household->update(['recorded_since' => '2026-05-01']);

        $this->assertSame(StatisticsBasis::Recorded, $this->basisOf('2026-05'));
    }

    public function test_recording_that_began_today_mixes_only_the_current_month(): void
    {
        $this->household->update(['recorded_since' => '2026-06-15']);

        $this->assertSame(StatisticsBasis::Calculated, $this->basisOf('2026-05'));
        $this->assertSame(StatisticsBasis::Mixed, $this->basisOf('2026-06'));
    }

    public function test_the_recorded_days_use_the_amount_that_was_really_paid(): void
    {
        $subscription = $this->monthly();
        Payment::factory()->paid(11_50)->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05']);

        $months = $this->byMonth($this->figures());

        // 5 May is before recording began, so it is calculated; 5 June is the recorded payment of 11.50; 5 July is calculated.
        $this->assertSame(10_00, $months['2026-05']);
        $this->assertSame(11_50, $months['2026-06']);
        $this->assertSame(10_00, $months['2026-07']);
    }

    public function test_a_due_payment_counts_at_the_price_of_its_day_and_a_skipped_one_as_nothing(): void
    {
        $due = $this->monthly(['cycle_start_date' => '2025-01-08', 'price_minor' => 7_00]);
        $skipped = $this->monthly(['cycle_start_date' => '2025-01-09', 'price_minor' => 4_00]);
        Payment::factory()->create(['subscription_id' => $due->id, 'due_on' => '2026-06-08']);
        Payment::factory()->skipped()->create(['subscription_id' => $skipped->id, 'due_on' => '2026-06-09']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(7_00 + 4_00, $months['2026-05']);
        $this->assertSame(7_00, $months['2026-06']);
    }

    public function test_a_recorded_day_without_a_payment_is_a_day_nothing_was_charged(): void
    {
        // It would be calculated to fall on 10 June, but recording has covered that day and stored nothing for it.
        $this->monthly(['cycle_start_date' => '2025-01-10']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-05']);
        $this->assertSame(0, $months['2026-06']);
        $this->assertSame(10_00, $months['2026-07']);
    }

    public function test_days_after_today_are_calculated_even_in_recorded_mode(): void
    {
        $this->monthly(['cycle_start_date' => '2025-01-25']);

        $months = $this->byMonth($this->figures());

        $this->assertSame(10_00, $months['2026-06']);
    }

    public function test_a_payment_before_recording_began_is_ignored(): void
    {
        $subscription = $this->monthly();
        // Such a row should not exist, but if one does the calculation still stands for those days.
        Payment::factory()->paid(99_00)->create(['subscription_id' => $subscription->id, 'due_on' => '2026-05-05']);

        $this->assertSame(10_00, $this->byMonth($this->figures())['2026-05']);
    }

    public function test_the_recorded_figures_follow_a_payment_being_paid_later_with_another_amount(): void
    {
        $subscription = $this->monthly();
        $payment = Payment::factory()->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05']);

        $this->assertSame(10_00, $this->byMonth($this->figures())['2026-06']);

        $payment->update(['status' => 'paid', 'amount_minor' => 12_34, 'currency' => 'EUR']);

        $this->assertSame(12_34, $this->byMonth($this->figures())['2026-06']);
    }

    public function test_a_household_back_in_projected_mode_is_calculated_whatever_payments_are_stored(): void
    {
        $subscription = $this->monthly();
        Payment::factory()->paid(11_50)->create(['subscription_id' => $subscription->id, 'due_on' => '2026-06-05']);
        $this->household->update(['tracking_mode' => TrackingMode::Projected]);

        $figures = $this->figures();

        $this->assertSame(10_00, $this->byMonth($figures)['2026-06']);
        $this->assertSame(StatisticsBasis::Calculated, $figures->basis(StatisticsWindow::Past));
    }
}
