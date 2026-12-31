<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\LifecycleAction;
use App\Enums\SubscriptionStatus;
use App\Support\SubscriptionLifecycle;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * On a Trial's end date, on the Household's own calendar day, a converting Trial becomes Active, a lapsing one becomes
 * Ended, and one cancelled after its cancel-by date becomes Cancelled. The clock is fixed and the scheduled command runs.
 */
class TrialDateChangesTest extends TestCase
{
    use BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function runAt(string $moment): int
    {
        $this->travelTo($moment);

        return app(SubscriptionLifecycle::class)->applyDue();
    }

    public function test_a_converting_trial_becomes_active_on_its_end_date(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');

        $this->assertSame(0, $this->runAt('2027-03-13 12:00:00'));
        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-03-14 08:00:00'));

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Active, $trial->status);
        // Its first payment is the day it started billing.
        $this->assertSame('2027-03-14', $trial->next_payment_date->toDateString());
        $this->assertTrue($trial->countsAsCostOn(CarbonImmutable::parse('2027-03-14')));
        $this->assertNull($trial->ends_on);
    }

    public function test_a_lapsing_trial_becomes_ended_on_its_end_date(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12', converts: false);

        $this->assertSame(0, $this->runAt('2027-03-13 12:00:00'));
        $this->assertSame(1, $this->runAt('2027-03-14 08:00:00'));

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Ended, $trial->status);
        $this->assertSame('2027-03-14', $trial->ends_on->toDateString());
        $this->assertFalse($trial->countsAsCostOn(CarbonImmutable::parse('2027-03-14')));
    }

    public function test_a_trial_cancelled_before_its_cancel_by_date_ends_on_its_end_date_without_ever_costing(): void
    {
        $this->travelTo('2027-03-10 12:00:00');
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');
        app(SubscriptionLifecycle::class)->apply($trial, LifecycleAction::Cancel);

        foreach (['2027-03-10', '2027-03-13', '2027-03-14', '2027-03-20'] as $day) {
            $this->assertFalse($trial->fresh()->countsAsCostOn(CarbonImmutable::parse($day)), $day);
        }

        $this->assertSame(0, $this->runAt('2027-03-13 12:00:00'));
        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-03-14 08:00:00'));

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Ended, $trial->status);
        $this->assertSame('2027-03-14', $trial->ends_on->toDateString());
    }

    public function test_a_trial_cancelled_after_its_cancel_by_date_becomes_cancelled_when_it_ends_and_pays_the_first_period(): void
    {
        $this->travelTo('2027-03-10 12:00:00');
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        app(SubscriptionLifecycle::class)->apply($trial, LifecycleAction::Cancel, new DateTimeImmutable('2027-04-14'));

        $this->assertSame(0, $this->runAt('2027-03-13 12:00:00'));
        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-03-14 08:00:00'));

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Cancelled, $trial->status);
        $this->assertSame('2027-04-14', $trial->ends_on->toDateString());
        // The first paid period counts as a cost, then it is over.
        $this->assertTrue($trial->countsAsCostOn(CarbonImmutable::parse('2027-04-13')));
        $this->assertFalse($trial->countsAsCostOn(CarbonImmutable::parse('2027-04-14')));

        $this->assertSame(0, $this->runAt('2027-04-13 12:00:00'));
        $this->assertSame(1, $this->runAt('2027-04-14 08:00:00'));
        $this->assertSame(SubscriptionStatus::Ended, $trial->fresh()->status);
        $this->assertSame('2027-04-14', $trial->fresh()->ends_on->toDateString());
    }

    public function test_the_edited_ends_on_date_is_the_one_that_ends_it(): void
    {
        $this->travelTo('2027-03-10 12:00:00');
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');
        app(SubscriptionLifecycle::class)->apply($trial, LifecycleAction::Cancel, new DateTimeImmutable('2027-04-02'));

        $this->runAt('2027-03-14 08:00:00');
        $this->assertSame(SubscriptionStatus::Cancelled, $trial->fresh()->status);

        $this->runAt('2027-04-02 08:00:00');
        $this->assertSame(SubscriptionStatus::Ended, $trial->fresh()->status);
    }

    public function test_it_catches_up_on_trials_whose_dates_were_missed(): void
    {
        $converting = $this->trial('2027-03-01');
        $lapsing = $this->trial('2027-03-02', converts: false);
        $late = $this->trial('2027-03-03', cancelBy: '2027-02-28', attributes: ['ends_on' => '2027-04-03']);
        $stale = $this->trial('2027-03-04', cancelBy: '2027-02-28', attributes: ['ends_on' => '2027-04-04']);

        // The Household was not looked at for weeks: the late-cancelled ones pass Cancelled and are Ended in the same run.
        $this->assertSame(6, $this->runAt('2027-04-20 12:00:00'));

        $this->assertSame(SubscriptionStatus::Active, $converting->fresh()->status);
        $this->assertSame(SubscriptionStatus::Ended, $lapsing->fresh()->status);
        $this->assertSame('2027-03-02', $lapsing->fresh()->ends_on->toDateString());
        $this->assertSame(SubscriptionStatus::Ended, $late->fresh()->status);
        $this->assertSame('2027-04-03', $late->fresh()->ends_on->toDateString());
        $this->assertSame(SubscriptionStatus::Ended, $stale->fresh()->status);
        $this->assertSame('2027-04-04', $stale->fresh()->ends_on->toDateString());
        // The payment that fell while the job slept is not left in the past.
        $this->assertSame('2027-05-01', $converting->fresh()->next_payment_date->toDateString());
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->trial('2027-03-14');
        $this->trial('2027-03-14', converts: false);
        $this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['ends_on' => '2027-04-14']);

        $this->assertSame(3, $this->runAt('2027-03-14 08:00:00'));
        $before = $this->household->subscriptions()->get()->map->getAttributes()->all();

        $this->assertSame(0, $this->runAt('2027-03-14 09:00:00'));
        $this->assertSame(0, $this->runAt('2027-03-15 09:00:00'));
        $this->assertEquals($before, $this->household->subscriptions()->get()->map->getAttributes()->all());
    }

    public function test_the_day_is_the_households_own_day(): void
    {
        $this->household->update(['timezone' => 'Pacific/Auckland']);
        $trial = $this->trial('2027-03-14');

        // 13 March 12:00 UTC is already 14 March, 01:00, in Auckland.
        $this->assertSame(1, $this->runAt('2027-03-13 12:00:00'));
        $this->assertSame(SubscriptionStatus::Active, $trial->fresh()->status);

        $this->household->update(['timezone' => 'America/Los_Angeles']);
        $other = $this->trial('2027-03-14');

        // The same moment is still the 13th, the evening before, in Los Angeles.
        $this->assertSame(0, $this->runAt('2027-03-14 06:00:00'));
        $this->assertSame(SubscriptionStatus::Trial, $other->fresh()->status);
        $this->assertSame(1, $this->runAt('2027-03-14 08:00:00'));
    }

    public function test_the_scheduled_command_does_it_hourly_and_with_no_household_key(): void
    {
        $trial = $this->trial('2027-03-14');
        $this->travelTo('2027-03-14 08:00:00');

        $this->artisan('subscriptions:apply-lifecycle')->expectsOutputToContain('Moved 1 Subscription(s)')->assertSuccessful();

        $this->assertSame(SubscriptionStatus::Active, $trial->fresh()->status);

        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, 'subscriptions:apply-lifecycle'));
        $this->assertSame('0 * * * *', $event->expression);
    }
}
