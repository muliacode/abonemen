<?php

namespace Tests\Feature\NeedsAction;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\User;
use App\Support\NeedsAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\Concerns\RendersPages;
use Tests\TestCase;

/**
 * The "Needs your attention" block on the dashboard: what is on it, what is not, who sees it and in whose day.
 *
 * The Household is in Europe/Amsterdam, so the moment 2027-03-10 12:00 UTC is 13:00 on 10 March there.
 */
class NeedsActionBlockTest extends TestCase
{
    use BuildsSubscriptions, BuildsTrials, RefreshDatabase, RendersPages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
    }

    private function dashboard(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->owner)->get(route('dashboard', $this->household));
    }

    public function test_the_dashboard_shows_what_needs_action_with_a_button_to_open_each_subscription(): void
    {
        $trial = $this->trial('2027-03-12', '2027-03-12', attributes: ['name' => 'Streamflix']);

        $this->dashboard()
            ->assertOk()
            ->assertSee('Needs your attention')
            ->assertSee('Streamflix')
            ->assertSee('Free trial ends in 2 days. Cancel by 12 March to avoid being charged.')
            ->assertSee(route('subscriptions.show', [$this->household, $trial->id]), false)
            ->assertSee('Open Subscription');
    }

    public function test_the_block_is_absent_when_there_is_nothing_to_do(): void
    {
        $this->subscription(['name' => 'Calm', 'next_payment_date' => '2027-03-11']);

        $this->dashboard()
            ->assertOk()
            ->assertDontSee('Needs your attention')
            ->assertDontSee('data-test="needs-action"', false);
    }

    public function test_a_subscription_that_renews_by_hand_says_renew_by_not_payment(): void
    {
        $this->subscription(['name' => 'Domain', 'renews_automatically' => false, 'next_payment_date' => '2027-03-12']);

        $this->dashboard()
            ->assertSee('Renew by 12 March. It does not renew by itself.')
            ->assertDontSee('Next payment');
    }

    public function test_every_kind_is_listed_and_nothing_else_is(): void
    {
        $this->trial('2027-03-12', '2027-03-12', attributes: ['name' => 'Trial one']);
        $this->subscription(['name' => 'Paused one', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-13', 'next_payment_date' => '2027-03-01']);
        $this->subscription(['name' => 'Cancelled one', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-11']);
        $this->subscription(['name' => 'By hand one', 'renews_automatically' => false, 'next_payment_date' => '2027-03-01']);
        $this->subscription(['name' => 'Term one', 'commitment_ends_on' => '2027-03-13']);

        $this->subscription(['name' => 'Ordinary payment', 'next_payment_date' => '2027-03-10']);
        $this->subscription(['name' => 'Far away', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-06-01']);
        $this->subscription(['name' => 'Gone', 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-03-11']);

        // The block alone: the rest of the dashboard lists upcoming payments, which is not what is under test.
        Livewire::actingAs($this->owner)->test('needs-action', ['household' => $this->household])
            ->assertSeeInOrder(['By hand one', 'Cancelled one', 'Trial one', 'Term one', 'Paused one'])
            ->assertDontSee('Ordinary payment')
            ->assertDontSee('Far away')
            ->assertDontSee('Gone');
    }

    public function test_it_reads_the_day_in_the_households_time_zone(): void
    {
        $this->subscription(['name' => 'Near midnight', 'status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-03-14']);

        // 23:30 UTC on 10 March is already 00:30 on 11 March in Amsterdam: the 14th is three days away there, four days away in UTC.
        $this->travelTo('2027-03-10 23:30:00');

        $this->assertCount(1, app(NeedsAction::class)->forUser($this->owner, $this->household));

        $this->household->update(['timezone' => 'America/Los_Angeles']);

        $this->assertCount(0, app(NeedsAction::class)->forUser($this->owner, $this->household->fresh()));
    }

    public function test_a_viewer_sees_the_same_list_as_an_owner_and_everything_in_it(): void
    {
        $this->subscription(['name' => 'Everyone sees', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);

        $this->dashboard($this->userWith(HouseholdRole::Viewer))->assertSee('Everyone sees');
    }

    public function test_a_role_that_reads_only_its_own_subscriptions_sees_only_those(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'self-only', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo(Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Own), 'web'));
        $user->assignHouseholdRole($this->household, 'self-only');
        $user->switchHousehold($this->household);

        $this->subscription(['name' => 'Mine', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11', 'holder_id' => $this->memberOf($user)->id]);
        $this->subscription(['name' => 'Not mine', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);

        $this->dashboard($user->fresh())->assertSee('Mine')->assertDontSee('Not mine');
    }

    public function test_it_lists_nothing_of_another_household(): void
    {
        $other = Household::factory()->create(['timezone' => 'Europe/Amsterdam']);
        $this->subscription(['name' => 'Elsewhere', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11', 'holder_id' => $other->members()->create(['name' => 'Someone'])->id], $other);

        $this->dashboard()->assertDontSee('Elsewhere');
        $this->assertSame([], app(NeedsAction::class)->forUser($this->owner, $this->household));
    }

    public function test_someone_outside_the_household_cannot_use_the_block(): void
    {
        $stranger = User::factory()->create();

        Livewire::actingAs($stranger)->test('needs-action', ['household' => $this->household])->assertForbidden();
    }

    public function test_the_lead_time_is_one_household_value_with_a_default_of_three_days(): void
    {
        $this->assertSame(3, $this->household->reminderLeadDays());

        config(['abonemen.reminder_lead_days' => 7]);
        $this->subscription(['name' => 'Next week', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-16']);

        $this->dashboard()->assertSee('Next week');
    }

    public function test_the_block_is_a_named_list_under_one_heading_and_every_button_names_its_subscription(): void
    {
        $this->subscription(['name' => 'First', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-11']);
        $this->subscription(['name' => 'Second', 'status' => SubscriptionStatus::Paused, 'resume_on' => '2027-03-12']);

        $page = $this->parse($this->dashboard()->getContent());

        $this->assertSame(1, $page->query('//h1')->length);
        $this->assertSame(1, $page->query('//section[@aria-labelledby="needs-action-heading"]/h2[@id="needs-action-heading"]')->length);
        $this->assertSame(2, $page->query('//section[@data-test="needs-action"]//ul/li//h3')->length);
        $this->assertSame(['Open Subscription First', 'Open Subscription Second'], array_map(fn ($node) => preg_replace('/\s+/', ' ', trim($node->textContent)), iterator_to_array($page->query('//a[@data-test="needs-action-open"]'))));
    }
}
