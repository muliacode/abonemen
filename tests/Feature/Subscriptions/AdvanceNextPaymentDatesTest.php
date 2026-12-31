<?php

namespace Tests\Feature\Subscriptions;

use App\Actions\Subscriptions\AdvanceNextPaymentDates;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The next payment date moves on by itself once it has passed, by the existing cycle calculation and on the
 * Household's own calendar day, except for Subscriptions that are not renewed automatically.
 */
class AdvanceNextPaymentDatesTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function advanceAt(string $moment): int
    {
        $this->travelTo($moment);

        return app(AdvanceNextPaymentDates::class)->handle();
    }

    public function test_a_date_that_has_passed_moves_to_the_next_payment_on_or_after_today(): void
    {
        $subscription = $this->subscription(['cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-01-10']);

        $this->assertSame(1, $this->advanceAt('2027-03-20 12:00:00'));

        $this->assertSame('2027-04-10', $subscription->fresh()->next_payment_date->toDateString());
    }

    public function test_a_payment_dated_today_is_still_to_come(): void
    {
        $subscription = $this->subscription(['cycle_start_date' => '2027-03-20', 'next_payment_date' => '2027-03-20']);

        $this->assertSame(0, $this->advanceAt('2027-03-20 22:00:00'));
        $this->assertSame('2027-03-20', $subscription->fresh()->next_payment_date->toDateString());

        $this->assertSame(1, $this->advanceAt('2027-03-21 00:30:00'));
        $this->assertSame('2027-04-20', $subscription->fresh()->next_payment_date->toDateString());
    }

    public function test_a_monthly_cycle_from_the_31st_falls_on_the_last_day_of_a_short_month_and_returns_to_the_31st(): void
    {
        $subscription = $this->subscription(['cycle_start_date' => '2027-01-31', 'next_payment_date' => '2027-01-31']);

        $this->advanceAt('2027-02-01 12:00:00');
        $this->assertSame('2027-02-28', $subscription->fresh()->next_payment_date->toDateString());

        $this->advanceAt('2027-03-01 12:00:00');
        $this->assertSame('2027-03-31', $subscription->fresh()->next_payment_date->toDateString());

        $this->advanceAt('2027-04-01 12:00:00');
        $this->assertSame('2027-04-30', $subscription->fresh()->next_payment_date->toDateString());
    }

    public function test_a_yearly_cycle_from_29_february_falls_on_28_february_in_a_common_year(): void
    {
        $subscription = $this->subscription(['cycle_count' => 1, 'cycle_unit' => 'year', 'cycle_start_date' => '2028-02-29', 'next_payment_date' => '2028-02-29']);

        $this->advanceAt('2028-03-01 12:00:00');
        $this->assertSame('2029-02-28', $subscription->fresh()->next_payment_date->toDateString());

        $this->advanceAt('2029-03-01 12:00:00');
        $this->assertSame('2030-02-28', $subscription->fresh()->next_payment_date->toDateString());

        $this->advanceAt('2032-03-01 12:00:00');
        $this->assertSame('2033-02-28', $subscription->fresh()->next_payment_date->toDateString());
    }

    public function test_every_n_days_weeks_months_and_years_are_counted_from_the_start(): void
    {
        $ten = $this->subscription(['cycle_count' => 10, 'cycle_unit' => 'day', 'cycle_start_date' => '2027-01-01', 'next_payment_date' => '2027-01-01']);
        $two = $this->subscription(['cycle_count' => 2, 'cycle_unit' => 'week', 'cycle_start_date' => '2027-01-01', 'next_payment_date' => '2027-01-01']);
        $quarter = $this->subscription(['cycle_count' => 3, 'cycle_unit' => 'month', 'cycle_start_date' => '2027-01-01', 'next_payment_date' => '2027-01-01']);

        $this->advanceAt('2027-02-05 12:00:00');

        $this->assertSame('2027-02-10', $ten->fresh()->next_payment_date->toDateString());
        $this->assertSame('2027-02-12', $two->fresh()->next_payment_date->toDateString());
        $this->assertSame('2027-04-01', $quarter->fresh()->next_payment_date->toDateString());
    }

    public function test_the_household_time_zone_decides_when_a_day_has_passed(): void
    {
        $auckland = Household::factory()->create(['timezone' => 'Pacific/Auckland']);
        $honolulu = Household::factory()->create(['timezone' => 'Pacific/Honolulu']);

        $dates = ['cycle_start_date' => '2027-06-15', 'next_payment_date' => '2027-06-15'];
        $inAuckland = $this->subscription([...$dates, 'holder_id' => $auckland->members()->create(['name' => 'A'])->id], $auckland);
        $inHonolulu = $this->subscription([...$dates, 'holder_id' => $honolulu->members()->create(['name' => 'H'])->id], $honolulu);

        // 15 June 14:00 UTC is already 16 June in Auckland and still 15 June, 04:00, in Honolulu.
        $this->advanceAt('2027-06-15 14:00:00');

        $this->assertSame('2027-07-15', $inAuckland->fresh()->next_payment_date->toDateString());
        $this->assertSame('2027-06-15', $inHonolulu->fresh()->next_payment_date->toDateString());
    }

    public function test_a_subscription_that_does_not_renew_automatically_keeps_its_date(): void
    {
        $subscription = $this->subscription(['renews_automatically' => false, 'cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-01-10']);

        $this->assertSame(0, $this->advanceAt('2027-03-20 12:00:00'));
        $this->assertSame('2027-01-10', $subscription->fresh()->next_payment_date->toDateString());
    }

    public function test_only_an_active_subscription_is_moved(): void
    {
        $dates = ['cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-01-10'];
        $others = array_map(fn (SubscriptionStatus $status) => $this->subscription([...$dates, 'status' => $status]), [
            SubscriptionStatus::Trial, SubscriptionStatus::Paused, SubscriptionStatus::Cancelled, SubscriptionStatus::Ended,
        ]);

        $this->assertSame(0, $this->advanceAt('2027-03-20 12:00:00'));

        foreach ($others as $subscription) {
            $this->assertSame('2027-01-10', $subscription->fresh()->next_payment_date->toDateString());
        }
    }

    public function test_it_does_not_read_any_protected_value(): void
    {
        $this->subscription(['name' => 'Netflix', 'cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-01-10']);

        // Reading a protected attribute needs the Household key: counting the queries shows it never asks for one.
        \DB::enableQueryLog();
        $this->advanceAt('2027-03-20 12:00:00');
        $sql = collect(\DB::getQueryLog())->pluck('query')->implode(' ');
        \DB::disableQueryLog();

        $this->assertStringNotContainsString('data_key', $sql);
    }

    public function test_the_command_runs_hourly_so_that_every_time_zone_rolls_over_in_time(): void
    {
        $subscription = $this->subscription(['cycle_start_date' => '2027-01-10', 'next_payment_date' => '2027-01-10']);
        $this->travelTo('2027-03-20 12:00:00');

        $this->artisan('subscriptions:advance-dates')->assertSuccessful();

        $this->assertSame('2027-04-10', $subscription->fresh()->next_payment_date->toDateString());

        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, 'subscriptions:advance-dates'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
    }
}
