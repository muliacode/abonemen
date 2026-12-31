<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdPermission;
use App\Enums\HouseholdRole;
use App\Enums\PermissionScope;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * The Subscription's page shows its status in words and, to whoever may change it, only the buttons that are valid right
 * now. Each asks for the one date it needs and starts from a sensible one.
 */
class LifecycleOnTheSubscriptionPageTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
    }

    private function page(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id]);
    }

    public function test_an_editor_sees_only_the_buttons_that_are_valid_for_the_status(): void
    {
        $expected = [
            [SubscriptionStatus::Active, ['pause', 'cancel', 'end'], ['resume', 'undo-cancel']],
            [SubscriptionStatus::Paused, ['resume', 'cancel', 'end'], ['pause', 'undo-cancel']],
            [SubscriptionStatus::Cancelled, ['undo-cancel', 'end'], ['pause', 'cancel', 'resume']],
            [SubscriptionStatus::Ended, [], ['pause', 'cancel', 'end', 'resume', 'undo-cancel']],
        ];

        foreach ($expected as [$status, $shown, $hidden]) {
            $subscription = $this->subscription(['status' => $status, 'resume_on' => '2027-04-01', 'ends_on' => '2027-04-01']);
            $page = $this->page($subscription, $this->userWith(HouseholdRole::Editor));

            foreach ($shown as $action) {
                $page->assertSeeHtml('data-test="lifecycle-'.$action.'"');
            }

            foreach ($hidden as $action) {
                $page->assertDontSeeHtml('data-test="lifecycle-'.$action.'"');
            }
        }
    }

    public function test_the_buttons_use_plain_words(): void
    {
        $this->page($this->subscription(['status' => SubscriptionStatus::Active]))
            ->assertSee('Pause')->assertSee('Cancel')->assertSee('Mark as ended')
            ->assertDontSee('Resume');

        $this->page($this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01']))->assertSee('Resume');
        $this->page($this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']))->assertSee('Undo cancel');
    }

    public function test_the_status_is_told_in_words_with_its_date(): void
    {
        $this->page($this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01']))
            ->assertSeeInOrder(['Paused', 'It starts again on 1 April 2027.']);

        $this->page($this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']))
            ->assertSee('It still counts as a cost until 1 April 2027.');

        $this->page($this->subscription(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-03-01']))
            ->assertSee('It ended on 1 March 2027.');
    }

    public function test_a_viewer_sees_the_status_but_no_actions_and_cannot_make_a_move(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $subscription = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01']);

        $page = $this->page($subscription, $viewer);

        $page->assertSee('It starts again on 1 April 2027.')
            ->assertDontSeeHtml('data-test="lifecycle-resume"')
            ->assertDontSeeHtml('data-test="lifecycle-cancel"')
            ->assertDontSeeHtml('data-test="lifecycle-copy"')
            ->call('start', 'resume')->assertForbidden();

        $this->page($subscription, $viewer)->call('start', 'end')->assertForbidden();
        $this->page($subscription, $viewer)->call('confirm')->assertForbidden();

        $this->assertSame(SubscriptionStatus::Paused, $subscription->fresh()->status);
    }

    public function test_a_role_for_its_own_subscriptions_can_move_only_those(): void
    {
        $user = User::factory()->create();
        $this->household->members()->create(['name' => $user->name, 'user_id' => $user->id]);
        $role = Role::create(['name' => 'contributor', 'guard_name' => 'web', 'household_id' => $this->household->id]);
        $role->givePermissionTo([
            Permission::findOrCreate(HouseholdPermission::ReadData->named(PermissionScope::Visible), 'web'),
            Permission::findOrCreate(HouseholdPermission::WriteData->named(PermissionScope::Own), 'web'),
        ]);
        $user->assignHouseholdRole($this->household, 'contributor');
        $user = $user->fresh();

        $own = $this->subscription(['holder_id' => $this->memberOf($user)->id]);
        $others = $this->subscription();

        $this->page($own, $user)->assertSeeHtml('data-test="lifecycle-end"')->call('start', 'pause')->assertHasNoErrors()->assertSet('pending', 'pause')->call('confirm');
        $this->assertSame(SubscriptionStatus::Paused, $own->fresh()->status);

        $this->page($others, $user)->assertOk()->assertDontSeeHtml('data-test="lifecycle-end"')->call('start', 'pause')->assertForbidden();
        $this->assertSame(SubscriptionStatus::Active, $others->fresh()->status);
    }

    public function test_pausing_asks_for_a_resume_date_that_starts_a_month_ahead(): void
    {
        $subscription = $this->subscription();

        $this->page($subscription)
            ->call('start', 'pause')
            ->assertSet('pending', 'pause')
            ->assertSet('date', '2027-04-10')
            ->assertSee('Starts again on')
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertSee('Paused until 10 April 2027.');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Paused, $subscription->status);
        $this->assertSame('2027-04-10', $subscription->resume_on->toDateString());
    }

    public function test_a_pause_without_a_usable_date_is_refused_beside_the_date(): void
    {
        $subscription = $this->subscription();

        $this->page($subscription)->call('start', 'pause')
            ->set('date', '')->call('confirm')->assertHasErrors(['date'])->assertSee('Choose the day it should start again.')
            ->set('date', '2027-03-10')->call('confirm')->assertHasErrors(['date'])->assertSee('Choose a day after today to start again.')
            ->set('date', 'not a date')->call('confirm')->assertHasErrors(['date']);

        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
    }

    public function test_cancelling_asks_for_an_ends_on_date_that_starts_at_the_next_payment(): void
    {
        $subscription = $this->subscription(['next_payment_date' => '2027-03-25']);

        $this->page($subscription)
            ->call('start', 'cancel')
            ->assertSet('date', '2027-03-25')
            ->assertSee('Ends on')
            ->call('confirm')
            ->assertHasNoErrors()
            ->assertSee('Cancelled. It ends on 25 March 2027.');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->status);
        $this->assertSame('2027-03-25', $subscription->ends_on->toDateString());
    }

    public function test_a_cancellation_ending_today_is_pointed_to_mark_as_ended(): void
    {
        $subscription = $this->subscription();

        $this->page($subscription)->call('start', 'cancel')->set('date', '2027-03-10')->call('confirm')
            ->assertHasErrors(['date'])
            ->assertSee('To stop it today, use Mark as ended.');
    }

    public function test_ending_by_hand_asks_to_confirm_first_and_then_ends_it(): void
    {
        $subscription = $this->subscription();

        $this->page($subscription)
            ->call('start', 'end')
            ->assertSet('pending', 'end')
            ->assertSee('An ended Subscription is final')
            ->call('confirm')
            ->assertSee('Marked as ended.')
            ->assertSeeHtml('data-test="lifecycle-copy"');

        $this->assertSame(SubscriptionStatus::Ended, $subscription->fresh()->status);
    }

    public function test_resuming_and_undoing_a_cancellation_need_no_date(): void
    {
        $paused = $this->subscription(['status' => SubscriptionStatus::Paused, 'resume_on' => '2027-04-01']);
        $this->page($paused)->call('start', 'resume')->assertSet('pending', null)->assertSee('Resumed. It is active again.');
        $this->assertSame(SubscriptionStatus::Active, $paused->fresh()->status);

        $cancelled = $this->subscription(['status' => SubscriptionStatus::Cancelled, 'ends_on' => '2027-04-01']);
        $this->page($cancelled)->call('start', 'undo-cancel')->assertSee('Cancellation undone. It is active again.');
        $this->assertSame(SubscriptionStatus::Active, $cancelled->fresh()->status);
    }

    public function test_a_move_that_is_no_longer_valid_is_refused_in_plain_words_and_changes_nothing(): void
    {
        $subscription = $this->subscription();
        $page = $this->page($subscription);

        // Someone else ended it while this page was open.
        $subscription->update(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-03-01']);

        $page->call('start', 'pause')
            ->assertHasErrors(['lifecycle'])
            ->assertSee('An ended Subscription is final. To start again, copy it as a new Subscription.');

        $this->assertSame(SubscriptionStatus::Ended, $subscription->fresh()->status);
    }

    public function test_an_unknown_action_is_not_found(): void
    {
        $this->page($this->subscription())->call('start', 'delete-everything')->assertNotFound();
    }

    public function test_the_action_in_the_dialog_cannot_be_chosen_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->page($this->subscription())->set('pending', 'end');
    }

    public function test_a_confirmation_cannot_be_forced_without_choosing_an_action_first(): void
    {
        $subscription = $this->subscription();

        $this->page($subscription)->call('confirm')->assertNotFound();
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
    }
}
