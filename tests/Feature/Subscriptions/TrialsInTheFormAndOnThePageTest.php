<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * A free trial is added with a quiet switch that asks three things, and its page says in words how long it is free and
 * by when to cancel. Today is 10 March 2027 in the Household's time zone (Europe/Amsterdam).
 */
class TrialsInTheFormAndOnThePageTest extends TestCase
{
    use BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
    }

    private function form(User $as, ?int $subscription = null): Testable
    {
        return Livewire::actingAs($as)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription]);
    }

    private function page(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function fillTrial(Testable $form): Testable
    {
        return $form->set('name', 'Disney+')->set('price', '9.99')->set('isTrial', true)->set('trialEndsOn', '2027-03-20');
    }

    public function test_the_switch_is_quiet_and_trial_fields_appear_only_after_it_is_on(): void
    {
        $form = $this->form($this->owner);

        $form->assertSee('This is a free trial')
            ->assertSeeHtml('data-test="subscription-next-payment-date"')
            ->assertDontSeeHtml('data-test="subscription-trial-fields"');

        $form->set('isTrial', true)
            ->assertSee('What happens when it ends?')
            ->assertSee('Starts billing')
            ->assertSee('Just stops')
            ->assertSeeHtml('data-test="subscription-trial-ends-on"')
            ->assertSeeHtml('data-test="subscription-trial-cancel-by"')
            ->assertDontSeeHtml('data-test="subscription-next-payment-date"');
    }

    public function test_adding_a_trial_asks_only_the_end_date_and_the_outcome_and_cancel_by_starts_as_the_end_date(): void
    {
        $form = $this->fillTrial($this->form($this->owner))->assertSet('trialCancelBy', '2027-03-20');

        $form->call('save')->assertHasNoErrors();

        $trial = Subscription::sole();
        $this->assertSame(SubscriptionStatus::Trial, $trial->status);
        $this->assertSame('2027-03-20', $trial->trial_ends_on->toDateString());
        $this->assertSame('2027-03-20', $trial->trial_cancel_by->toDateString());
        $this->assertTrue($trial->trial_converts);
        // The first payment is the day the free period ends, and the cycle counts from it.
        $this->assertSame('2027-03-20', $trial->next_payment_date->toDateString());
        $this->assertSame('2027-03-20', $trial->cycle_start_date->toDateString());
        $this->assertNull($trial->ends_on);
        // The price is known from today, so a Price change during the free period still applies to the first payment.
        $this->assertSame('2027-03-10', $trial->prices()->sole()->effective_from->toDateString());
    }

    public function test_the_cancel_by_date_can_be_earlier_and_the_trial_can_just_stop(): void
    {
        $this->fillTrial($this->form($this->owner))
            ->set('trialCancelBy', '2027-03-18')
            ->set('trialOutcome', 'stops')
            ->call('save')
            ->assertHasNoErrors();

        $trial = Subscription::sole();
        $this->assertSame('2027-03-18', $trial->trial_cancel_by->toDateString());
        $this->assertFalse($trial->trial_converts);
    }

    public function test_moving_the_end_date_moves_a_cancel_by_date_that_was_left_alone_but_not_one_that_was_set(): void
    {
        $this->form($this->owner)->set('isTrial', true)
            ->set('trialEndsOn', '2027-03-20')->assertSet('trialCancelBy', '2027-03-20')
            ->set('trialEndsOn', '2027-03-25')->assertSet('trialCancelBy', '2027-03-25')
            ->set('trialCancelBy', '2027-03-22')
            ->set('trialEndsOn', '2027-03-30')->assertSet('trialCancelBy', '2027-03-22');
    }

    public function test_a_blank_cancel_by_date_means_the_end_date(): void
    {
        $this->fillTrial($this->form($this->owner))->set('trialCancelBy', '')->call('save')->assertHasNoErrors();

        $this->assertSame('2027-03-20', Subscription::sole()->trial_cancel_by->toDateString());
    }

    public function test_the_dates_are_checked_in_plain_words(): void
    {
        $this->fillTrial($this->form($this->owner))->set('trialEndsOn', '2027-03-10')->call('save')
            ->assertHasErrors(['trialEndsOn'])
            ->assertSee('Choose a day after today.');

        $this->fillTrial($this->form($this->owner))->set('trialCancelBy', '2027-03-21')->call('save')
            ->assertHasErrors(['trialCancelBy'])
            ->assertSee('cannot be after the day the free period ends');

        $this->fillTrial($this->form($this->owner))->set('trialEndsOn', '')->call('save')->assertHasErrors(['trialEndsOn']);
        $this->fillTrial($this->form($this->owner))->set('trialOutcome', 'sometimes')->call('save')->assertHasErrors(['trialOutcome']);

        $this->assertSame(0, Subscription::count());
    }

    public function test_the_end_date_is_checked_on_the_households_own_day(): void
    {
        // 10 March 23:30 in Amsterdam is already 11 March in Auckland, where "after today" starts on the 12th.
        $this->household->update(['timezone' => 'Pacific/Auckland']);
        $this->travelTo('2027-03-10 22:30:00');

        $this->fillTrial($this->form($this->owner))->set('trialEndsOn', '2027-03-11')->call('save')->assertHasErrors(['trialEndsOn']);
        $this->fillTrial($this->form($this->owner))->set('trialEndsOn', '2027-03-12')->call('save')->assertHasNoErrors();
    }

    public function test_a_plain_subscription_does_not_ask_about_trials_and_ignores_stale_trial_fields(): void
    {
        $this->form($this->owner)->set('name', 'Netflix')->set('price', '15.99')->set('trialEndsOn', '2027-01-01')->set('nextPaymentDate', '2027-04-01')->call('save')->assertHasNoErrors();

        $subscription = Subscription::sole();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertNull($subscription->trial_ends_on);
    }

    public function test_a_viewer_cannot_add_a_trial(): void
    {
        Livewire::actingAs($this->userWith(HouseholdRole::Viewer))->test('subscription-form', ['household' => $this->household])->assertForbidden();
    }

    public function test_a_trial_is_changed_as_a_trial_without_the_switch(): void
    {
        $trial = $this->trial('2027-03-20', cancelBy: '2027-03-18');

        $form = $this->form($this->owner, $trial->id)
            ->assertDontSee('This is a free trial')
            ->assertSet('trialEndsOn', '2027-03-20')
            ->assertSet('trialCancelBy', '2027-03-18')
            ->assertSet('trialOutcome', 'converts');

        $form->set('trialEndsOn', '2027-03-25')->set('trialCancelBy', '2027-03-23')->set('trialOutcome', 'stops')->call('save')->assertHasNoErrors();

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Trial, $trial->status);
        $this->assertSame('2027-03-25', $trial->trial_ends_on->toDateString());
        $this->assertSame('2027-03-23', $trial->trial_cancel_by->toDateString());
        $this->assertFalse($trial->trial_converts);
        $this->assertSame('2027-03-25', $trial->next_payment_date->toDateString());
        $this->assertSame('2027-03-25', $trial->cycle_start_date->toDateString());
    }

    public function test_a_trial_that_waits_for_its_cancellation_cannot_be_moved_past_its_ends_on_date(): void
    {
        $trial = $this->trial('2027-03-20', cancelBy: '2027-03-08', attributes: ['ends_on' => '2027-04-20']);

        $this->form($this->owner, $trial->id)->set('trialEndsOn', '2027-04-20')->call('save')->assertHasErrors(['trialEndsOn']);
        $this->form($this->owner, $trial->id)->set('trialEndsOn', '2027-03-25')->call('save')->assertHasNoErrors();
        $this->assertSame('2027-04-20', $trial->fresh()->ends_on->toDateString());

        // Set to just stop, it has nothing left to cancel.
        $this->form($this->owner, $trial->id)->set('trialOutcome', 'stops')->call('save')->assertHasNoErrors();
        $this->assertNull($trial->fresh()->ends_on);
    }

    public function test_a_trial_whose_last_day_has_come_can_still_be_saved_but_not_moved_to_a_past_day(): void
    {
        // The hourly command has not moved it yet.
        $trial = $this->trial('2027-03-10', cancelBy: '2027-03-08');

        $this->form($this->owner, $trial->id)->set('name', 'Renamed')->call('save')->assertHasNoErrors();
        $this->assertSame('Renamed', $trial->fresh()->name);

        $this->form($this->owner, $trial->id)->set('trialEndsOn', '2027-03-09')->call('save')->assertHasErrors(['trialEndsOn']);
    }

    public function test_changing_an_active_subscription_shows_no_trial_fields(): void
    {
        $this->form($this->owner, $this->subscription()->id)->assertDontSee('This is a free trial')->assertDontSeeHtml('data-test="subscription-trial-fields"');
    }

    public function test_the_page_says_how_long_it_is_free_and_by_when_to_cancel(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12', attributes: ['price_minor' => 999]);

        $this->page($trial)
            ->assertSee('Trial')
            ->assertSee('Free until 14 March 2027. Cancel by 12 March 2027 to avoid being charged.')
            ->assertSee('After that it costs')
            ->assertSee('every month')
            ->assertSee('First payment');
    }

    public function test_the_last_days_are_told_as_today_and_tomorrow(): void
    {
        $this->page($this->trial('2027-03-11', cancelBy: '2027-03-10'))->assertSee('Free until tomorrow. Cancel by today to avoid being charged.');
        $this->page($this->trial('2027-03-12', cancelBy: '2027-03-11'))->assertSee('Cancel by tomorrow to avoid being charged.');
    }

    public function test_after_the_cancel_by_date_the_page_says_the_charge_is_coming(): void
    {
        $this->page($this->trial('2027-03-14', cancelBy: '2027-03-09'))
            ->assertSee('Free until 14 March 2027. The last day to cancel for free has passed, so you will be charged then.')
            ->assertDontSee('to avoid being charged');
    }

    public function test_a_trial_that_just_stops_says_so(): void
    {
        $this->page($this->trial('2027-03-14', cancelBy: '2027-03-12', converts: false))
            ->assertSee('Free until 14 March 2027. Then it stops and you will not be charged.')
            ->assertDontSeeHtml('data-test="lifecycle-cancel"')
            ->assertDontSee('First payment');
    }

    public function test_a_late_cancellation_is_told_with_the_day_it_ends(): void
    {
        $this->page($this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['ends_on' => '2027-04-14']))
            ->assertSee('so it ends on 14 April 2027 and you still pay for the first period')
            ->assertSeeHtml('data-test="lifecycle-undo-cancel"')
            ->assertDontSeeHtml('data-test="lifecycle-cancel"');
    }

    public function test_cancelling_in_time_asks_nothing_but_to_confirm_and_costs_nothing(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');

        $page = $this->page($trial)->call('start', 'cancel')->assertSet('pending', 'cancel')
            ->assertDontSeeHtml('data-test="lifecycle-date"')
            ->assertSee('It stops on 14 March 2027, when the free period ends. You will not be charged.')
            ->assertDontSeeHtml('data-test="lifecycle-warning"');

        $page->call('confirm')->assertHasNoErrors()
            ->assertSee('Cancelled. It stops on 14 March 2027 and you will not be charged.')
            ->assertSee('Then it stops and you will not be charged.');

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Trial, $trial->status);
        $this->assertFalse($trial->trial_converts);
    }

    public function test_cancelling_too_late_offers_the_end_of_the_first_period_to_edit_and_warns_about_the_charge(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['price_minor' => 999]);

        $page = $this->page($trial)->call('start', 'cancel')
            ->assertSet('date', '2027-04-14')
            ->assertSeeHtml('data-test="lifecycle-date"')
            ->assertSeeHtml('data-test="lifecycle-warning"')
            ->assertSee('9.99');

        $page->set('date', '2027-04-01')->call('confirm')->assertHasNoErrors()->assertSee('Cancelled. It ends on 1 April 2027.');

        $trial->refresh();
        $this->assertSame(SubscriptionStatus::Trial, $trial->status);
        $this->assertSame('2027-04-01', $trial->ends_on->toDateString());
        $this->assertTrue($trial->trial_converts);
    }

    public function test_the_ends_on_date_cannot_be_inside_the_free_period(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09');

        $this->page($trial)->call('start', 'cancel')->set('date', '2027-03-14')->call('confirm')
            ->assertHasErrors(['date'])
            ->assertSee('Choose a day after the free period ends.');

        $this->assertNull($trial->fresh()->ends_on);
    }

    public function test_a_late_cancellation_can_be_undone_from_the_page(): void
    {
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-09', attributes: ['ends_on' => '2027-04-14']);

        $this->page($trial)->call('start', 'undo-cancel')->assertHasNoErrors()->assertSee('Cancellation undone. It starts billing when the free period ends.');

        $this->assertNull($trial->fresh()->ends_on);
        $this->assertSame(SubscriptionStatus::Trial, $trial->fresh()->status);
    }

    public function test_a_viewer_cannot_cancel_a_trial(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $trial = $this->trial('2027-03-14', cancelBy: '2027-03-12');

        $this->page($trial, $viewer)->assertSee('Free until 14 March 2027')->assertDontSeeHtml('data-test="lifecycle-cancel"')->call('start', 'cancel')->assertForbidden();
        $this->page($trial, $viewer)->call('confirm')->assertForbidden();

        $this->assertTrue($trial->fresh()->trial_converts);
    }
}
