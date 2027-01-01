<?php

namespace Tests\Feature\Visibility;

use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\TestCase;

/**
 * The one definition of "visible": Subscription::scopeReadableBy, and the policy that asks it. Each row of the matrix is a
 * person, each column a Subscription; the scope and the policy must say the same thing.
 */
class ReadableByTest extends TestCase
{
    use BuildsSubscriptions, BuildsVisibility, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->makeEveryone();
    }

    private const ALL = ['Follows the default', 'Everyone sees', 'Restricted alone', 'Restricted and shared with a person', 'Restricted and shared with a role', 'Restricted but held'];

    public function test_when_the_household_is_visible_to_everyone_only_restricted_ones_are_narrowed(): void
    {
        $this->makeOneOfEach();

        $expected = [
            'owner' => self::ALL,
            'editor' => self::ALL,
            'contributor' => ['Follows the default', 'Everyone sees', 'Restricted and shared with a role'],
            'viewer' => ['Follows the default', 'Everyone sees'],
            'guest' => ['Follows the default', 'Everyone sees', 'Restricted and shared with a person'],
            'holder' => ['Follows the default', 'Everyone sees', 'Restricted but held'],
        ];

        foreach ($expected as $person => $names) {
            $this->assertSame($names, $this->readableNames($this->people[$person]), $person);
        }
    }

    public function test_when_the_household_hides_its_default_those_that_follow_it_are_hidden_from_viewers_and_contributors(): void
    {
        $this->makeOneOfEach();
        $this->householdDefault(HouseholdVisibility::Hidden);

        $expected = [
            'owner' => self::ALL,
            'editor' => self::ALL,
            'contributor' => ['Everyone sees', 'Restricted and shared with a role'],
            'viewer' => ['Everyone sees'],
            'guest' => ['Everyone sees', 'Restricted and shared with a person'],
            'holder' => ['Everyone sees', 'Restricted but held'],
        ];

        foreach ($expected as $person => $names) {
            $this->assertSame($names, $this->readableNames($this->people[$person]), $person);
        }
    }

    public function test_a_holder_sees_what_they_hold_whatever_it_is_set_to_and_whatever_their_role_reads(): void
    {
        $this->householdDefault(HouseholdVisibility::Hidden);

        foreach ([Visibility::HouseholdDefault, Visibility::Restricted] as $visibility) {
            $held = $this->subscription(['name' => "Held {$visibility->value}", 'visibility' => $visibility, 'holder_id' => $this->memberOf($this->people['contributor'])->id]);

            $this->assertContains($held->name, $this->readableNames($this->people['contributor']));
            $this->assertTrue($this->people['contributor']->can('view', $held));
        }
    }

    public function test_the_policy_and_the_scope_agree_for_every_person_and_every_subscription(): void
    {
        $this->makeOneOfEach();

        foreach ([HouseholdVisibility::Everyone, HouseholdVisibility::Hidden] as $default) {
            $this->householdDefault($default);

            foreach ($this->people as $person => $user) {
                $readable = $this->readableNames($user);

                foreach ($this->subs as $subscription) {
                    $this->assertSame(
                        in_array($subscription->name, $readable, true),
                        $user->can('view', $subscription->fresh()),
                        "{$person} and {$subscription->name} with a default of {$default->value}",
                    );
                }
            }
        }
    }

    public function test_a_role_shared_with_does_not_reach_another_role_and_follows_a_role_change(): void
    {
        $this->makeOneOfEach();

        // The Viewer is not the Contributor role the Subscription is shared with; made a Contributor, they are.
        $this->assertNotContains('Restricted and shared with a role', $this->readableNames($this->people['viewer']));

        $this->people['viewer']->assignHouseholdRole($this->household, HouseholdRole::Contributor);

        $this->assertContains('Restricted and shared with a role', $this->readableNames($this->people['viewer']->fresh()));
    }

    public function test_someone_who_is_not_a_member_reads_nothing_even_when_shared_with(): void
    {
        $this->makeOneOfEach();
        $stranger = User::factory()->create();
        $this->share($this->subs['restricted'], user: $stranger);

        $this->assertSame([], $this->readableNames($stranger));
        $this->assertFalse($stranger->can('view', $this->subs['everyone']));
    }

    public function test_it_never_reaches_another_household(): void
    {
        $this->makeOneOfEach();
        $other = Household::factory()->create();
        $otherSub = Subscription::factory()->create(['household_id' => $other->id, 'holder_id' => $this->memberOf($this->owner)->id, 'category_id' => $this->household->fallbackCategory()->id, 'name' => 'Elsewhere', 'visibility' => Visibility::Everyone]);

        foreach ($this->people as $user) {
            $this->assertNotContains('Elsewhere', $this->readableNames($user));
        }

        $this->assertSame([], Subscription::query()->readableBy($this->people['viewer'], $other)->pluck('id')->all());
        $this->assertNotNull($otherSub);
    }

    public function test_a_new_household_and_a_new_subscription_are_visible_to_everyone(): void
    {
        $this->assertSame(HouseholdVisibility::Everyone, Household::factory()->create()->fresh()->default_visibility);

        $subscription = $this->subscription(['name' => 'Plain']);

        $this->assertSame(Visibility::HouseholdDefault, $subscription->fresh()->visibility);
        $this->assertSame(['Plain'], $this->readableNames($this->people['viewer']));
    }
}
