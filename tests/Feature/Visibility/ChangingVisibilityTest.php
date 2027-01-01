<?php

namespace Tests\Feature\Visibility;

use App\Actions\Households\RemoveMember;
use App\Actions\Subscriptions\ChangeVisibility;
use App\Data\VisibilityChoice;
use App\Enums\HouseholdRole;
use App\Enums\HouseholdVisibility;
use App\Enums\Visibility;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VisibilityGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsVisibility;
use Tests\TestCase;

/**
 * Who may change who sees a Subscription, how it is asked for on the form, and where the Owner sets the Household default.
 */
class ChangingVisibilityTest extends TestCase
{
    use BuildsSubscriptions, BuildsVisibility, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->makeEveryone();
    }

    private function edit(User $as, Subscription $subscription): Testable
    {
        return Livewire::actingAs($as)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function add(User $as): Testable
    {
        return Livewire::actingAs($as)->test('subscription-form', ['household' => $this->household])
            ->set('name', 'Gift')->set('price', '20.00')->set('cycleCount', 1)->set('cycleUnit', 'month')->set('nextPaymentDate', now()->addDays(10)->format('Y-m-d'));
    }

    // ---- the Household default

    public function test_an_owner_sets_the_household_default_and_it_reaches_what_follows_it(): void
    {
        $follows = $this->subscription(['name' => 'Follows']);
        $viewer = $this->people['viewer'];

        $this->assertSame(['Follows'], $this->readableNames($viewer));

        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])
            ->assertSet('defaultVisibility', 'everyone')
            ->set('defaultVisibility', 'hidden')
            ->call('updateHousehold')
            ->assertHasNoErrors();

        $this->assertSame(HouseholdVisibility::Hidden, $this->household->fresh()->default_visibility);
        $this->assertSame([], $this->readableNames($viewer));
        $this->assertSame(['Follows'], $this->readableNames($this->people['editor']));

        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])
            ->set('defaultVisibility', 'everyone')->call('updateHousehold');

        $this->assertSame(['Follows'], $this->readableNames($viewer));
    }

    public function test_the_settings_say_how_many_subscriptions_a_change_reaches_before_it_is_saved(): void
    {
        $this->subscription(['visibility' => Visibility::HouseholdDefault]);
        $this->subscription(['visibility' => Visibility::HouseholdDefault]);
        $this->subscription(['visibility' => Visibility::Everyone]);
        $this->subscription(['visibility' => Visibility::Restricted]);

        $page = Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household]);

        $page->assertSee('2 Subscriptions are set to &quot;Household default&quot; and follow this choice.', false);
    }

    public function test_the_change_is_announced_in_numbers_when_it_is_chosen(): void
    {
        $this->subscription(['visibility' => Visibility::HouseholdDefault]);
        $this->subscription(['visibility' => Visibility::HouseholdDefault]);

        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])
            ->set('defaultVisibility', 'hidden')
            ->assertSee('Saving this changes who can see 2 Subscriptions');
    }

    public function test_the_settings_tell_the_owner_an_editor_cannot_be_kept_from_a_subscription(): void
    {
        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])
            ->assertSee('Owners and Editors always see everything. To keep a Subscription from someone, make them a Contributor.');
    }

    public function test_nobody_but_an_owner_sets_the_household_default(): void
    {
        foreach (['editor', 'contributor', 'viewer'] as $who) {
            $page = Livewire::actingAs($this->people[$who])->test('pages::households.edit', ['household' => $this->household]);

            $page->assertDontSee('data-test="household-default-visibility"', false)->set('defaultVisibility', 'hidden')->call('updateHousehold')->assertForbidden();
        }

        $this->assertSame(HouseholdVisibility::Everyone, $this->household->fresh()->default_visibility);
    }

    public function test_a_value_that_is_not_a_choice_is_refused(): void
    {
        Livewire::actingAs($this->owner)->test('pages::households.edit', ['household' => $this->household])
            ->set('defaultVisibility', 'nobody')->call('updateHousehold')->assertHasErrors(['defaultVisibility']);

        $this->assertSame(HouseholdVisibility::Everyone, $this->household->fresh()->default_visibility);
    }

    // ---- one Subscription

    public function test_an_editor_restricts_a_subscription_and_shares_it_with_a_person_and_a_role(): void
    {
        $subscription = $this->subscription(['name' => 'Gift']);

        $this->edit($this->people['editor'], $subscription)
            ->assertSet('visibility', 'household')
            ->set('visibility', 'restricted')
            ->set('visibilityUsers', [(string) $this->people['guest']->id])
            ->set('visibilityRoles', ['contributor'])
            ->call('save')
            ->assertHasNoErrors();

        $subscription = $subscription->fresh();

        $this->assertSame(Visibility::Restricted, $subscription->visibility);
        $this->assertSame(['Gift'], $this->readableNames($this->people['guest']));
        $this->assertSame(['Gift'], $this->readableNames($this->people['contributor']));
        $this->assertSame([], $this->readableNames($this->people['viewer']));
        $this->assertSame(['Gift'], $this->readableNames($this->people['editor']));
    }

    public function test_the_form_opens_with_what_is_set_and_saving_without_changes_keeps_it(): void
    {
        $this->makeOneOfEach();
        $shared = $this->subs['shared-user'];
        $this->share($shared, role: HouseholdRole::Viewer);

        $form = $this->edit($this->owner, $shared);

        $form->assertSet('visibility', 'restricted')->assertSet('visibilityUsers', [(string) $this->people['guest']->id])->assertSet('visibilityRoles', ['viewer'])->call('save')->assertHasNoErrors();

        $this->assertSame(2, $shared->visibilityGrants()->count());
        $this->assertSame(1, VisibilityGrant::query()->where('subscription_id', $shared->id)->whereNotNull('user_id')->count());
    }

    public function test_a_share_for_someone_who_became_an_editor_survives_saving_something_else(): void
    {
        $subscription = $this->subscription(['name' => 'Gift', 'visibility' => Visibility::Restricted]);
        $this->share($subscription, user: $this->people['guest']);
        $this->people['guest']->assignHouseholdRole($this->household, HouseholdRole::Editor);

        $this->edit($this->owner, $subscription)->set('name', 'Gift club')->call('save')->assertHasNoErrors();

        $this->assertSame(1, $subscription->visibilityGrants()->where('user_id', $this->people['guest']->id)->count());

        $this->people['guest']->assignHouseholdRole($this->household, HouseholdRole::Viewer);
        $this->assertSame(['Gift club'], $this->readableNames($this->people['guest']->fresh()));
    }

    public function test_choosing_the_household_default_or_everyone_again_drops_the_people_it_was_shared_with(): void
    {
        $this->makeOneOfEach();

        foreach (['household', 'everyone'] as $choice) {
            $this->edit($this->owner, $this->subs['shared-user'])->set('visibility', $choice)->call('save')->assertHasNoErrors();

            $this->assertSame(0, $this->subs['shared-user']->visibilityGrants()->count(), $choice);

            // Restricted again starts from nobody, not from what was shared before.
            $this->edit($this->owner, $this->subs['shared-user'])->assertSet('visibilityUsers', [])->assertSet('visibilityRoles', []);
        }
    }

    public function test_people_and_roles_that_cannot_be_offered_are_never_stored(): void
    {
        $subscription = $this->subscription();
        $outsider = User::factory()->create();

        $this->edit($this->owner, $subscription)
            ->set('visibility', 'restricted')
            ->set('visibilityUsers', [(string) $outsider->id, (string) $this->people['editor']->id, 'x', ['a']])
            ->set('visibilityRoles', ['owner', 'editor', 'nonsense'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, $subscription->visibilityGrants()->count(), 'Not a stranger, and not someone who sees everything anyway.');
    }

    public function test_the_action_itself_refuses_a_user_from_another_household_and_a_role_that_sees_everything(): void
    {
        $subscription = $this->subscription();
        $outsider = User::factory()->create();

        app(ChangeVisibility::class)->handle($subscription, new VisibilityChoice(Visibility::Restricted, [$outsider->id, $this->people['guest']->id], [HouseholdRole::Owner, HouseholdRole::Editor, HouseholdRole::Viewer]));

        $this->assertSame([$this->people['guest']->id], $subscription->visibilityGrants()->whereNotNull('user_id')->pluck('user_id')->all());
        $this->assertSame(['viewer'], $subscription->visibilityGrants()->whereNotNull('role')->pluck('role')->all());
    }

    public function test_a_choice_that_is_not_one_is_refused(): void
    {
        $this->edit($this->owner, $this->subscription())->set('visibility', 'secret')->call('save')->assertHasErrors(['visibility']);
    }

    public function test_the_picker_offers_the_people_whose_role_visibility_narrows_by_name(): void
    {
        $form = $this->edit($this->owner, $this->subscription())->set('visibility', 'restricted');

        $offered = $form->instance()->sharePeople->pluck('userId')->all();

        $this->assertEqualsCanonicalizing([$this->people['contributor']->id, $this->people['viewer']->id, $this->people['guest']->id, $this->people['holder']->id], $offered);
        $this->assertNotContains($this->people['editor']->id, $offered);
        $this->assertNotContains($this->owner->id, $offered);

        $form->assertSee('Also let these people see it')->assertSee($this->memberOf($this->people['guest'])->label())->assertSee('Everyone with a role');
    }

    public function test_the_picker_is_only_there_for_restricted(): void
    {
        $this->edit($this->owner, $this->subscription())->assertSee('Who can see this')->assertDontSee('Also let these people see it')->set('visibility', 'restricted')->assertSee('Also let these people see it');
    }

    public function test_the_three_choices_are_plain_and_the_default_says_what_it_is_now(): void
    {
        $this->householdDefault(HouseholdVisibility::Hidden);

        $this->edit($this->owner, $this->subscription())
            ->assertSee('Household default')
            ->assertSee('Visible to everyone')
            ->assertSee('Restricted')
            ->assertSee('Follows the Household&#039;s choice, which is now: Hidden from Viewers and Contributors.', false);
    }

    public function test_adding_a_subscription_can_choose_who_sees_it(): void
    {
        $this->add($this->people['editor'])->set('visibility', 'restricted')->set('visibilityRoles', ['viewer'])->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();

        $this->assertSame(Visibility::Restricted, $subscription->visibility);
        $this->assertSame(['Gift'], $this->readableNames($this->people['viewer']));
        $this->assertSame(['Gift'], $this->readableNames($this->people['guest']), 'Also a Viewer.');
        $this->assertSame([], $this->readableNames($this->people['contributor']), 'Not a Viewer.');
    }

    public function test_a_new_subscription_follows_the_household_default_unless_told_otherwise(): void
    {
        $this->add($this->people['editor'])->call('save')->assertHasNoErrors();

        $this->assertSame(Visibility::HouseholdDefault, Subscription::sole()->visibility);
    }

    // ---- who may

    public function test_a_contributor_changes_visibility_on_what_they_hold_and_on_nothing_else(): void
    {
        $contributor = $this->people['contributor'];
        $mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($contributor)->id]);
        $theirs = $this->subscription(['name' => 'Theirs']);

        $this->edit($contributor, $mine)->set('visibility', 'restricted')->set('visibilityUsers', [(string) $this->people['guest']->id])->call('save')->assertHasNoErrors();

        $this->assertSame(Visibility::Restricted, $mine->fresh()->visibility);
        $this->assertSame(['Mine', 'Theirs'], $this->readableNames($this->people['guest']));
        $this->assertSame(['Mine', 'Theirs'], $this->readableNames($contributor));
        $this->assertSame(['Theirs'], $this->readableNames($this->people['viewer']));

        // What someone else holds and is visible to them cannot be changed; what is hidden from them is not even found.
        Livewire::actingAs($contributor)->test('subscription-form', ['household' => $this->household, 'subscription' => $theirs->id])->assertForbidden();
        $this->assertSame(Visibility::HouseholdDefault, $theirs->fresh()->visibility);

        $theirs->update(['visibility' => Visibility::Restricted]);
        Livewire::actingAs($contributor)->test('subscription-form', ['household' => $this->household, 'subscription' => $theirs->id])->assertNotFound();
    }

    public function test_a_contributor_who_hides_what_they_hold_still_sees_it(): void
    {
        $contributor = $this->people['contributor'];
        $mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($contributor)->id]);

        $this->edit($contributor, $mine)->set('visibility', 'restricted')->call('save')->assertHasNoErrors();

        $this->assertSame(['Mine'], $this->readableNames($contributor));
        $this->actingAs($contributor)->get(route('subscriptions.show', [$this->household, $mine->id]))->assertOk();
    }

    public function test_a_viewer_cannot_change_visibility_and_the_ability_follows_the_permission_to_change(): void
    {
        $subscription = $this->subscription(['visibility' => Visibility::Everyone]);

        Livewire::actingAs($this->people['viewer'])->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id])->assertForbidden();

        foreach (['owner' => true, 'editor' => true, 'contributor' => false, 'viewer' => false] as $who => $may) {
            $this->assertSame($may, $this->people[$who]->can('changeVisibility', $subscription), $who);
        }

        $held = $this->subscription(['holder_id' => $this->memberOf($this->people['contributor'])->id]);
        $this->assertTrue($this->people['contributor']->can('changeVisibility', $held));
        $this->assertFalse($this->people['viewer']->can('changeVisibility', $held));
    }

    public function test_an_editor_cannot_be_kept_from_a_subscription_which_is_the_documented_limit(): void
    {
        $subscription = $this->subscription(['name' => 'A gift', 'visibility' => Visibility::Restricted]);
        $this->householdDefault(HouseholdVisibility::Hidden);

        $editor = $this->people['editor'];

        $this->assertSame(['A gift'], $this->readableNames($editor));
        $this->assertTrue($editor->can('view', $subscription));

        // Sharing with everyone else does not change it, and nobody can share it "away" from the Editor.
        $this->edit($this->owner, $subscription)->set('visibility', 'restricted')->set('visibilityUsers', [(string) $this->people['guest']->id])->call('save');
        $this->assertSame(['A gift'], $this->readableNames($editor));

        // To keep it from someone, they are a Contributor instead.
        $editor->assignHouseholdRole($this->household, HouseholdRole::Contributor);
        $this->assertSame([], $this->readableNames($editor->fresh()));
    }

    public function test_the_subscription_page_tells_whoever_may_change_it_who_sees_it(): void
    {
        $this->makeOneOfEach();
        $guestName = $this->memberOf($this->people['guest'])->label();

        $page = fn (User $user, Subscription $subscription) => Livewire::actingAs($user)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id]);

        $page($this->owner, $this->subs['shared-user'])->assertSee('Who can see this')->assertSee("Owners, Editors and the Holder, plus {$guestName}");
        $page($this->owner, $this->subs['shared-role'])->assertSee('Owners, Editors and the Holder, plus everyone who is a Contributor');
        $page($this->owner, $this->subs['restricted'])->assertSee('Owners, Editors and the Holder');
        $page($this->owner, $this->subs['everyone'])->assertSee('Everyone in the Household');

        // Someone who was shared with it, and may not change it, is not told who else is.
        $page($this->people['guest'], $this->subs['shared-user'])->assertOk()->assertDontSee('Who can see this')->assertDontSee('Owners, Editors and the Holder, plus');
    }

    public function test_removing_a_member_takes_what_was_shared_with_them_along(): void
    {
        $this->makeOneOfEach();
        $guest = $this->people['guest'];

        app(RemoveMember::class)->handle($this->memberOf($guest));

        $this->assertSame(0, VisibilityGrant::query()->where('user_id', $guest->id)->count());
        $this->assertSame([], $this->readableNames($guest->fresh()));
    }
}
