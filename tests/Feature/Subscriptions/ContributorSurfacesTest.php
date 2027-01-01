<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdRole;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Export\ExportContext;
use App\Export\ExportScope;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Support\ContributorRole;
use App\Support\ReminderAudience;
use App\Support\Reminders;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\Concerns\BuildsTrials;
use Tests\TestCase;

/**
 * A Contributor changes only the Subscriptions their own Member holds. This goes through every way to act on a
 * Subscription that exists, each time on one held by someone else, and checks that the same action on their own works.
 *
 * The Household here is visible to everyone, so a Contributor sees everything a Member sees; Visibility has its own tests.
 */
class ContributorSurfacesTest extends TestCase
{
    use BuildsSubscriptions, BuildsTrials, RefreshDatabase;

    private User $contributor;

    private Subscription $mine;

    private Subscription $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');

        $this->contributor = $this->userWith(HouseholdRole::Contributor);
        $this->mine = $this->subscription(['name' => 'Mine', 'holder_id' => $this->memberOf($this->contributor)->id]);
        $this->theirs = $this->subscription(['name' => 'Theirs']);
    }

    private function page(Subscription $subscription): Testable
    {
        return Livewire::actingAs($this->contributor)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id]);
    }

    private function form(array $parameters): Testable
    {
        return Livewire::actingAs($this->contributor)->test('subscription-form', ['household' => $this->household, ...$parameters]);
    }

    private function prices(Subscription $subscription): Testable
    {
        return Livewire::actingAs($this->contributor)->test('subscription-prices', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    /**
     * The one Subscription added since the test began.
     */
    private function added(): Subscription
    {
        return Subscription::query()->whereNotIn('id', [$this->mine->id, $this->theirs->id])->sole();
    }

    // The policy, one row per ability.

    public function test_the_abilities_on_each_subscription(): void
    {
        $gate = Gate::forUser($this->contributor);
        $household = [Subscription::class, $this->household];
        $endedMine = $this->subscription(['holder_id' => $this->memberOf($this->contributor)->id, 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01']);

        $this->assertTrue($gate->allows('viewAny', $household));
        $this->assertTrue($gate->allows('create', $household));
        $this->assertFalse($gate->allows('assignHolder', $household));

        foreach ([$this->mine, $this->theirs] as $subscription) {
            $this->assertTrue($gate->allows('view', $subscription), 'a Contributor still reads what a Member reads');
        }

        foreach (['update', 'changeLifecycle'] as $ability) {
            $this->assertTrue($gate->allows($ability, $this->mine), "{$ability} own");
            $this->assertFalse($gate->allows($ability, $this->theirs), "{$ability} someone else's");
        }

        $this->assertTrue($gate->allows('copy', $endedMine));
        $this->assertFalse($gate->allows('copy', $this->subscription(['status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01'])));

        $this->assertFalse($gate->allows('delete', $this->mine), 'deleting is off until an Owner switches it on');
        $this->assertFalse($gate->allows('delete', $this->theirs));
    }

    public function test_when_an_owner_allows_deleting_a_contributor_deletes_only_what_they_hold(): void
    {
        app(ContributorRole::class)->allowDelete($this->household, true);
        $gate = Gate::forUser($this->contributor->fresh());

        $this->assertTrue($gate->allows('delete', $this->mine));
        $this->assertFalse($gate->allows('delete', $this->theirs));

        app(ContributorRole::class)->allowDelete($this->household, false);

        $this->assertFalse(Gate::forUser($this->contributor->fresh())->allows('delete', $this->mine));
    }

    public function test_a_contributor_holds_nothing_in_a_household_they_are_not_in(): void
    {
        $other = Household::factory()->create();
        $foreign = $this->subscription(['holder_id' => $this->memberOf($this->userWith(HouseholdRole::Owner, $other), $other)->id, 'category_id' => $other->fallbackCategory()->id], $other);
        $gate = Gate::forUser($this->contributor);

        foreach (['view', 'update', 'delete', 'changeLifecycle', 'copy'] as $ability) {
            $this->assertFalse($gate->allows($ability, $foreign), $ability);
        }

        $this->assertFalse($gate->allows('create', [Subscription::class, $other]));
    }

    // The edit form.

    public function test_the_edit_form_opens_and_saves_for_their_own_subscription_only(): void
    {
        $this->form(['subscription' => $this->theirs->id])->assertForbidden();

        $this->form(['subscription' => $this->mine->id])->assertOk()->set('name', 'Mine, renamed')->call('save')->assertHasNoErrors();

        $this->assertSame('Mine, renamed', $this->mine->fresh()->name);
        $this->assertSame('Theirs', $this->theirs->fresh()->name);
    }

    public function test_the_edit_page_is_forbidden_for_someone_elses_subscription_and_found_only_in_the_household(): void
    {
        $this->actingAs($this->contributor)->get(route('subscriptions.edit', [$this->household, $this->theirs->id]))->assertForbidden();
        $this->actingAs($this->contributor)->get(route('subscriptions.edit', [$this->household, $this->mine->id]))->assertOk();

        $other = Household::factory()->create();
        $foreign = $this->subscription(['holder_id' => $this->memberOf($this->userWith(HouseholdRole::Owner, $other), $other)->id, 'category_id' => $other->fallbackCategory()->id], $other);

        // The id of a Subscription in another Household is not found through this one, and the other Household is not theirs.
        $this->actingAs($this->contributor)->get(route('subscriptions.edit', [$this->household, $foreign->id]))->assertNotFound();
        $this->actingAs($this->contributor)->get(route('subscriptions.edit', [$other, $foreign->id]))->assertForbidden();
        $this->actingAs($this->contributor)->get(route('subscriptions.show', [$this->household, $foreign->id]))->assertNotFound();
    }

    public function test_the_subscription_being_changed_cannot_be_swapped_for_another_in_the_browser(): void
    {
        $form = $this->form(['subscription' => $this->mine->id]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $form->set('subscriptionId', $this->theirs->id);
    }

    public function test_the_page_cannot_be_pointed_at_another_subscription_in_the_browser(): void
    {
        $page = $this->page($this->mine);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $page->set('subscriptionId', $this->theirs->id);
    }

    public function test_a_contributor_cannot_reassign_a_subscription_to_another_member_even_by_changing_the_form(): void
    {
        $partner = $this->memberOf($this->owner);

        $this->form(['subscription' => $this->mine->id])
            ->assertDontSeeHtml('data-test="subscription-holder"')
            ->set('holderId', $partner->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($this->memberOf($this->contributor)->id, $this->mine->fresh()->holder_id);
    }

    public function test_a_new_subscription_is_always_held_by_the_contributors_own_member(): void
    {
        $partner = $this->memberOf($this->owner);

        $this->form([])
            ->set('name', 'Disney+')->set('price', '9.99')->set('nextPaymentDate', '2027-04-01')
            ->set('holderId', $partner->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($this->memberOf($this->contributor)->id, $this->added()->holder_id);
    }

    public function test_a_contributor_adds_a_trial_and_a_commitment_to_their_own_subscription_only(): void
    {
        $this->form([])
            ->set('name', 'Disney+')->set('price', '9.99')->set('isTrial', true)->set('trialEndsOn', '2027-03-20')
            ->call('save')->assertHasNoErrors();

        $own = $this->added();
        $this->assertSame(SubscriptionStatus::Trial, $own->status);
        $this->assertSame($this->memberOf($this->contributor)->id, $own->holder_id);

        $theirTrial = $this->trial('2027-03-20');
        $this->form(['subscription' => $theirTrial->id])->assertForbidden();

        $this->form(['subscription' => $this->mine->id])
            ->set('commitmentEndsOn', '2027-09-20')->call('save')->assertHasNoErrors();
        $this->assertNotNull($this->mine->fresh()->commitment_ends_on);
        $this->assertNull($this->theirs->fresh()->commitment_ends_on);
    }

    // The lifecycle buttons.

    public function test_the_lifecycle_buttons_work_on_their_own_subscription_and_are_forbidden_on_someone_elses(): void
    {
        $page = $this->page($this->mine)->assertSeeHtml('data-test="lifecycle-pause"');
        $page->call('start', 'pause')->assertHasNoErrors()->call('confirm');
        $this->assertSame(SubscriptionStatus::Paused, $this->mine->fresh()->status);

        $theirTrial = $this->trial('2027-03-20');

        foreach ([$this->theirs, $theirTrial] as $subscription) {
            $this->page($subscription)->assertOk()->assertDontSeeHtml('data-test="lifecycle-pause"')->assertDontSeeHtml('data-test="lifecycle-cancel"');

            foreach (['activate', 'pause', 'cancel', 'end', 'resume', 'undo-cancel'] as $action) {
                $this->page($subscription)->call('start', $action)->assertForbidden();
            }

            $this->page($subscription)->call('confirm')->assertForbidden();
        }

        $this->assertSame(SubscriptionStatus::Active, $this->theirs->fresh()->status);
        $this->assertSame(SubscriptionStatus::Trial, $theirTrial->fresh()->status);
    }

    public function test_the_edit_and_delete_buttons_show_only_for_what_they_may_do(): void
    {
        $this->page($this->mine)->assertSeeHtml('data-test="subscription-edit-button"')->assertDontSeeHtml('data-test="subscription-delete-button"');
        $this->page($this->theirs)->assertDontSeeHtml('data-test="subscription-edit-button"')->assertDontSeeHtml('data-test="subscription-delete-button"');

        app(ContributorRole::class)->allowDelete($this->household, true);

        $this->page($this->mine)->assertSeeHtml('data-test="subscription-edit-button"')->assertSeeHtml('data-test="subscription-delete-button"');
        $this->page($this->theirs)->assertDontSeeHtml('data-test="subscription-delete-button"');
    }

    // Price changes.

    public function test_a_price_change_is_recorded_on_their_own_subscription_only(): void
    {
        $before = $this->theirs->price_minor;

        $this->prices($this->theirs)->assertOk()->set('price', '20')->call('record')->assertForbidden();
        $this->prices($this->mine)->set('price', '20')->set('startsOn', '2027-03-10')->call('record')->assertHasNoErrors();

        $this->assertSame(2000, $this->mine->fresh()->price_minor);
        $this->assertSame($before, $this->theirs->fresh()->price_minor);
        $this->prices($this->theirs)->assertDontSeeHtml('data-test="price-change-button"');
    }

    // Deleting.

    public function test_deleting_is_forbidden_until_an_owner_allows_it_and_then_only_for_their_own(): void
    {
        $this->page($this->mine)->call('confirmDelete')->assertForbidden();
        $this->page($this->mine)->call('delete')->assertForbidden();
        $this->assertNotNull($this->mine->fresh());

        app(ContributorRole::class)->allowDelete($this->household, true);

        $this->page($this->theirs)->call('confirmDelete')->assertForbidden();
        $this->page($this->theirs)->call('delete')->assertForbidden();
        $this->assertNotNull($this->theirs->fresh());

        $this->page($this->mine)->call('delete')->assertHasNoErrors()->assertRedirect(route('subscriptions.index', $this->household));
        $this->assertNull($this->mine->fresh());
    }

    // Copying.

    public function test_copying_works_for_their_own_ended_subscription_and_is_forbidden_for_someone_elses(): void
    {
        $mineEnded = $this->subscription(['name' => 'Old mine', 'holder_id' => $this->memberOf($this->contributor)->id, 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01']);
        $theirsEnded = $this->subscription(['name' => 'Old theirs', 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01']);

        $this->form(['copy' => $theirsEnded->id])->assertForbidden();
        $this->form(['copy' => $this->theirs->id])->assertForbidden();
        $this->form(['copy' => $mineEnded->id])->assertOk()->assertSet('name', 'Old mine')->assertSet('holderId', $this->memberOf($this->contributor)->id);

        $this->page($theirsEnded)->assertOk()->assertDontSeeHtml('data-test="lifecycle-copy"');
        $this->page($mineEnded)->assertSeeHtml('data-test="lifecycle-copy"');
    }

    // Confirming Payments in Recorded mode.

    public function test_a_contributor_confirms_the_payments_of_what_they_hold_and_no_others(): void
    {
        $this->household->update(['tracking_mode' => 'recorded', 'recorded_since' => '2027-03-01']);
        $mine = Payment::factory()->create(['subscription_id' => $this->mine->id, 'due_on' => '2027-03-08']);
        $theirs = Payment::factory()->create(['subscription_id' => $this->theirs->id, 'due_on' => '2027-03-08']);

        $list = fn (array $parameters = []) => Livewire::actingAs($this->contributor)->test('payments-list', ['household' => $this->household, ...$parameters]);

        // Both are on the list they may read, but only their own can be confirmed.
        $this->assertSame([true, false], $list()->instance()->rows->sortBy('id')->pluck('canConfirm')->all());

        foreach (['pay', 'skip', 'reopen', 'edit'] as $action) {
            $list()->call($action, $theirs->id)->assertForbidden();
            $list(['subscription' => $this->theirs->id])->call($action, $theirs->id)->assertForbidden();
        }

        $this->assertSame(PaymentStatus::Due, $theirs->fresh()->status);

        $list()->call('pay', $mine->id)->assertHasNoErrors();
        $this->assertSame(PaymentStatus::Paid, $mine->fresh()->status);
        $this->assertTrue(Gate::forUser($this->contributor)->allows('confirmPayment', $this->mine));
        $this->assertFalse(Gate::forUser($this->contributor)->allows('confirmPayment', $this->theirs));
    }

    // Exports.

    public function test_an_export_covers_what_they_may_read_and_never_the_whole_household(): void
    {
        $context = ExportContext::for($this->household, $this->contributor, ExportScope::Visible);

        $this->assertEqualsCanonicalizing([$this->mine->id, $this->theirs->id], $context->subscriptions()->pluck('id')->all());

        $this->expectException(AuthorizationException::class);

        ExportContext::for($this->household, $this->contributor, ExportScope::Household);
    }

    public function test_the_whole_household_download_is_forbidden(): void
    {
        $url = route('households.export.download', [$this->household, 'json']);

        $this->actingAs($this->contributor)->get($url)->assertOk();
        $this->actingAs($this->contributor)->get($url.'?scope=household')->assertForbidden();
    }

    // Reminders.

    public function test_a_contributor_is_reminded_only_of_what_they_hold(): void
    {
        $day = CarbonImmutable::parse('2027-03-10', 'Europe/Amsterdam');
        $mine = $this->subscription(['holder_id' => $this->memberOf($this->contributor)->id, 'next_payment_date' => '2027-03-12', 'cycle_start_date' => '2027-01-12']);
        $theirs = $this->subscription(['next_payment_date' => '2027-03-12', 'cycle_start_date' => '2027-01-12']);

        $recipients = app(ReminderAudience::class)->of($this->household);
        $due = app(Reminders::class)->due([$mine, $theirs], $recipients, $day, 3);

        $this->assertEqualsCanonicalizing(
            [[$mine->id, $this->contributor->id], [$mine->id, $this->owner->id], [$theirs->id, $this->owner->id]],
            array_map(fn ($reminder) => [$reminder->subscription->id, $reminder->userId], $due),
        );
    }

    // Everything else a Household holds.

    public function test_the_households_own_lists_stay_with_those_who_manage_all_of_them(): void
    {
        foreach (['manageCategories', 'managePaymentMethods', 'manageMembers', 'update'] as $ability) {
            $this->assertFalse(Gate::forUser($this->contributor)->allows($ability, $this->household), $ability);
        }
    }
}
