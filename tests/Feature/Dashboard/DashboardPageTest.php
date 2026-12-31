<?php

namespace Tests\Feature\Dashboard;

use App\Data\ConvertingTrial;
use App\Enums\CycleUnit;
use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use App\Support\TrialConversions;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The default screen: costs per currency with their period, what is due this month, and what is coming up, all on the
 * Household's own calendar day. The sums themselves are tested in SubscriptionTotalsTest.
 */
class DashboardPageTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2026-06-15 10:00:00');
    }

    private function dashboard(?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::dashboard', ['current_household' => $this->household]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function add(string $name, int $minor, array $attributes = []): void
    {
        $this->subscription([
            'name' => $name,
            'price_minor' => $minor,
            'cycle_start_date' => '2026-06-20',
            'next_payment_date' => '2026-06-20',
            ...$attributes,
        ]);
    }

    public function test_an_empty_household_points_to_adding_the_first_subscription(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('Add your first subscription')
            ->assertSee(route('subscriptions.create', $this->household))
            ->assertDontSee('About ');
    }

    public function test_a_viewer_sees_the_dashboard_but_is_not_offered_to_add(): void
    {
        $this->add('Netflix', 1299);

        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('Netflix')
            ->assertSee('About 12.99 EUR a month')
            ->assertDontSee('subscription-add-button', false);

        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('dashboard', $this->household))->assertDontSee('dashboard-add-first', false);
    }

    public function test_an_empty_household_shows_a_viewer_no_add_button(): void
    {
        $this->actingAs($this->userWith(HouseholdRole::Viewer))->get(route('dashboard', $this->household))
            ->assertOk()
            ->assertSee('Nothing has been added to this Household yet.')
            ->assertDontSee('dashboard-add-first', false);
    }

    public function test_the_monthly_equivalent_and_this_months_payments_are_said_with_their_currency_and_period(): void
    {
        $this->add('Cloud storage', 12000, ['cycle_unit' => CycleUnit::Year]);
        $this->add('Streaming', 1299);

        $this->dashboard()
            ->assertSee('About 22.99 EUR a month')
            ->assertSee("This month you'll pay 132.99 EUR");
    }

    public function test_each_currency_has_its_own_figures_and_nothing_is_converted(): void
    {
        $this->add('Netflix', 1000);
        $this->add('Hosting', 2000, ['currency' => 'USD']);

        $this->dashboard()
            ->assertSee('About 10.00 EUR a month')
            ->assertSee('About 20.00 USD a month')
            ->assertDontSee('30.00');
    }

    public function test_paused_ended_and_trial_subscriptions_are_left_out_of_the_totals(): void
    {
        $this->add('Netflix', 1000);
        $this->add('Gym', 5000, ['status' => SubscriptionStatus::Paused, 'resume_on' => '2026-09-01']);
        $this->add('Old', 7000, ['status' => SubscriptionStatus::Ended, 'ends_on' => '2026-01-01']);

        $this->dashboard()->assertSee('About 10.00 EUR a month')->assertDontSee('Gym')->assertDontSee('Old');
    }

    public function test_coming_up_names_the_subscription_the_date_the_price_and_who_holds_it(): void
    {
        $this->add('Netflix', 1299);

        $this->dashboard()
            ->assertSee('Coming up')
            ->assertSee('Netflix')
            ->assertSee('Saturday 20 June')
            ->assertSee('12.99 EUR')
            ->assertSee('Held by '.$this->memberOf($this->owner)->label());
    }

    public function test_nothing_coming_up_is_said_in_words(): void
    {
        $this->add('Yearly', 1000, ['cycle_unit' => CycleUnit::Year, 'cycle_start_date' => '2025-09-01', 'next_payment_date' => '2026-09-01']);

        $this->dashboard()->assertSee('Nothing is due in the next 30 days.');
    }

    public function test_today_is_the_households_day_not_the_servers(): void
    {
        // 23:30 in UTC on the 14th is already the 15th in Amsterdam.
        $this->travelTo('2026-06-14 23:30:00');
        $this->add('Netflix', 1299, ['cycle_start_date' => '2026-06-15', 'next_payment_date' => '2026-06-15']);

        $this->dashboard()->assertSee('Monday 15 June')->assertSee('today');
    }

    public function test_a_subscription_that_is_renewed_by_hand_says_renew_by(): void
    {
        $this->add('Domain', 1500, ['renews_automatically' => false, 'cycle_start_date' => '2026-03-10', 'next_payment_date' => '2026-06-25']);

        $this->dashboard()->assertSee('Renew by')->assertSee('Thursday 25 June');
    }

    public function test_it_shows_only_this_households_subscriptions(): void
    {
        $other = Household::factory()->create(['main_currency' => 'EUR']);
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $this->subscription(['name' => 'Their secret', 'price_minor' => 99900, 'holder_id' => $this->memberOf($stranger, $other)->id], $other);
        $this->add('Ours', 1000);

        $this->dashboard()->assertSee('Ours')->assertDontSee('Their secret')->assertSee('About 10.00 EUR a month');
    }

    public function test_someone_outside_the_household_is_refused(): void
    {
        $this->actingAs(User::factory()->withHousehold()->create())->get(route('dashboard', $this->household))->assertForbidden();
    }

    public function test_trials_set_to_convert_are_a_quiet_line_outside_the_totals(): void
    {
        $this->add('Netflix', 1000);
        $trial = $this->subscription(['name' => 'Disney', 'price_minor' => 1199, 'status' => SubscriptionStatus::Trial]);

        // The resolver (#15) tells which Trials convert; the page only prints what it is given.
        $this->app->instance(TrialConversions::class, new class($trial) extends TrialConversions
        {
            public function __construct(private Subscription $trial) {}

            public function of(Subscription $subscription): ?ConvertingTrial
            {
                return $subscription->is($this->trial)
                    ? new ConvertingTrial($subscription, CarbonImmutable::parse('2026-06-22'), Money::ofMinor(1199, 'EUR'))
                    : null;
            }
        });

        $this->dashboard()
            ->assertSee('Will start billing')
            ->assertSee('Disney')
            ->assertSee('11.99 EUR every month, from Monday 22 June')
            ->assertSee('About 10.00 EUR a month')
            ->assertDontSee('About 21.99');
    }

    public function test_the_trial_line_is_left_out_when_no_trial_will_convert(): void
    {
        $this->add('Netflix', 1000);

        $this->dashboard()->assertDontSee('Will start billing');
    }
}
