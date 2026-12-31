<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Household;
use App\Support\SubscriptionLifecycle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * A Paused Subscription returns to Active on its resume date, and a Cancelled one becomes Ended on its "ends on" date,
 * on the Household's own calendar day, and running it again changes nothing.
 */
class ApplyLifecycleChangesTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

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

    public function test_a_paused_subscription_returns_to_active_on_its_resume_date(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01', 'next_payment_date' => '2027-03-15', 'cycle_start_date' => '2027-03-15']);

        $this->assertSame(0, $this->runAt('2027-03-31 12:00:00'));
        $this->assertSame(SubscriptionStatus::Paused, $subscription->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-04-01 08:00:00'));

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertNull($subscription->resume_on);
        // The payment that fell while it was paused is not left in the past.
        $this->assertSame('2027-04-15', $subscription->next_payment_date->toDateString());
    }

    public function test_a_cancelled_subscription_becomes_ended_on_its_ends_on_date(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']);

        $this->assertSame(0, $this->runAt('2027-03-31 12:00:00'));
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-04-01 08:00:00'));

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Ended, $subscription->status);
        $this->assertSame('2027-04-01', $subscription->ends_on->toDateString());
    }

    public function test_it_catches_up_on_dates_that_were_missed(): void
    {
        $paused = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-01']);
        $cancelled = $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-02']);

        $this->assertSame(2, $this->runAt('2027-04-10 12:00:00'));

        $this->assertSame(SubscriptionStatus::Active, $paused->fresh()->status);
        $this->assertSame(SubscriptionStatus::Ended, $cancelled->fresh()->status);
        $this->assertSame('2027-03-02', $cancelled->fresh()->ends_on->toDateString());
    }

    public function test_the_day_is_the_households_own_day(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']);

        // 22:30 UTC on 31 March is already 1 April in Amsterdam (UTC+2), so it ends now.
        $this->assertSame(1, $this->runAt('2027-03-31 22:30:00'));
        $this->assertSame(SubscriptionStatus::Ended, $subscription->fresh()->status);

        $losAngeles = Household::factory()->create(['timezone' => 'America/Los_Angeles']);
        $other = $this->subscription([
            'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01',
            'holder_id' => $losAngeles->members()->create(['name' => 'L'])->id,
            'category_id' => Category::factory()->create(['household_id' => $losAngeles->id])->id,
        ], $losAngeles);

        // Still 31 March in Los Angeles.
        $this->assertSame(0, $this->runAt('2027-04-01 05:00:00'));
        $this->assertSame(SubscriptionStatus::Cancelled, $other->fresh()->status);

        $this->assertSame(1, $this->runAt('2027-04-01 08:00:00'));
        $this->assertSame(SubscriptionStatus::Ended, $other->fresh()->status);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01']);
        $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']);

        $this->assertSame(2, $this->runAt('2027-04-01 12:00:00'));
        $this->assertSame(0, $this->runAt('2027-04-01 13:00:00'));
        $this->assertSame(0, $this->runAt('2027-04-02 13:00:00'));
    }

    public function test_it_leaves_everything_else_alone(): void
    {
        $active = $this->subscription(['status' => SubscriptionStatus::Active]);
        $trial = $this->subscription(['status' => SubscriptionStatus::Trial]);
        $ended = $this->subscription(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-01-01']);

        $this->assertSame(0, $this->runAt('2028-01-01 12:00:00'));

        $this->assertSame(SubscriptionStatus::Active, $active->fresh()->status);
        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);
        $this->assertSame(SubscriptionStatus::Ended, $ended->fresh()->status);
    }

    public function test_the_command_runs_it_and_is_scheduled_hourly(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']);
        $this->travelTo('2027-04-01 12:00:00');

        $this->artisan('subscriptions:apply-lifecycle')->expectsOutputToContain('Moved 1 Subscription(s)')->assertSuccessful();

        $this->assertSame(SubscriptionStatus::Ended, $subscription->fresh()->status);

        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command, 'subscriptions:apply-lifecycle'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
    }
}
