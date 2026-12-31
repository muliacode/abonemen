<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\HouseholdRole;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Editor edits a Subscription, hands it to another Member, and deletes it for good after a warning. A Viewer only reads.
 */
class EditingAndDeletingASubscriptionTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
    }

    private function edit(Subscription $subscription, User $as): Testable
    {
        return Livewire::actingAs($as)->test('subscription-form', ['household' => $this->household, 'subscription' => $subscription->id]);
    }

    public function test_the_form_opens_with_what_is_stored_including_the_price_as_it_was_typed(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create();
        $subscription = $this->subscription(['name' => 'Spotify', 'price_minor' => 1099, 'notes' => 'Family plan', 'payment_method_id' => $method->id, 'cycle_count' => 3, 'cycle_unit' => 'week']);

        $this->edit($subscription, $this->owner)
            ->assertSet('name', 'Spotify')
            ->assertSet('price', '10.99')
            ->assertSet('currency', 'EUR')
            ->assertSet('cycleCount', '3')
            ->assertSet('cycleUnit', 'week')
            ->assertSet('notes', 'Family plan')
            ->assertSet('paymentMethodId', $method->id)
            ->assertSet('holderId', $subscription->holder_id);
    }

    public function test_an_editor_changes_a_subscription_and_hands_it_to_another_member(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $partner = $this->memberOf($this->userWith(HouseholdRole::Viewer));
        $subscription = $this->subscription(['name' => 'Spotify']);

        $this->edit($subscription, $editor)
            ->set('name', 'Spotify Family')
            ->set('price', '17,99')
            ->set('holderId', $partner->id)
            ->call('save')
            ->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame('Spotify Family', $subscription->name);
        $this->assertSame(1799, $subscription->price_minor);
        $this->assertSame($partner->id, $subscription->holder_id);
    }

    public function test_the_payment_method_can_be_taken_away_again(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create();
        $subscription = $this->subscription(['payment_method_id' => $method->id]);

        $this->edit($subscription, $this->owner)->set('paymentMethodId', '')->call('save')->assertHasNoErrors();

        $this->assertNull($subscription->fresh()->payment_method_id);
    }

    public function test_saving_something_else_keeps_the_day_the_cycle_counts_from(): void
    {
        // A monthly cycle begun on the 31st sits on the 28th for February and must return to the 31st.
        $subscription = $this->subscription([
            'cycle_start_date' => '2027-01-31',
            'next_payment_date' => '2027-02-28',
        ]);

        $this->edit($subscription, $this->owner)->set('name', 'Renamed')->call('save')->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame('2027-02-28', $subscription->next_payment_date->toDateString());
        $this->assertSame('2027-01-31', $subscription->cycle_start_date->toDateString());
    }

    public function test_switching_to_automatic_renewal_moves_a_date_that_has_passed(): void
    {
        $this->travelTo('2027-03-10 12:00:00');
        $subscription = $this->subscription(['renews_automatically' => false, 'cycle_start_date' => '2027-01-31', 'next_payment_date' => '2027-01-31']);

        $this->edit($subscription, $this->owner)->set('renewsAutomatically', true)->call('save')->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame('2027-03-31', $subscription->next_payment_date->toDateString());
        $this->assertSame('2027-01-31', $subscription->cycle_start_date->toDateString());
    }

    public function test_typing_a_new_date_starts_the_cycle_from_it(): void
    {
        $subscription = $this->subscription(['cycle_start_date' => '2027-01-31', 'next_payment_date' => '2027-02-28']);

        $this->edit($subscription, $this->owner)->set('nextPaymentDate', '2027-06-15')->call('save')->assertHasNoErrors();

        $subscription->refresh();

        $this->assertSame('2027-06-15', $subscription->next_payment_date->toDateString());
        $this->assertSame('2027-06-15', $subscription->cycle_start_date->toDateString());
    }

    public function test_a_viewer_cannot_open_the_edit_page_or_save_a_change(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $subscription = $this->subscription(['name' => 'Spotify']);

        $this->actingAs($viewer)->get(route('subscriptions.edit', [$this->household, $subscription->id]))->assertForbidden();
        $this->edit($subscription, $viewer)->assertForbidden();

        $this->assertSame('Spotify', $subscription->fresh()->name);
    }

    public function test_a_subscription_of_another_household_is_not_found(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $foreign = $this->subscription(['holder_id' => $this->memberOf($stranger, $other)->id], $other);

        // Own household's route with the other household's id.
        $this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $foreign->id]))->assertNotFound();
        $this->actingAs($this->owner)->get(route('subscriptions.edit', [$this->household, $foreign->id]))->assertNotFound();
        $this->actingAs($stranger)->get(route('subscriptions.show', [$this->household, $this->subscription()->id]))->assertForbidden();
    }

    public function test_an_editor_deletes_a_subscription_after_a_warning_that_past_statistics_change(): void
    {
        $editor = $this->userWith(HouseholdRole::Editor);
        $subscription = $this->subscription(['name' => 'Spotify']);

        $this->actingAs($editor)->get(route('subscriptions.show', [$this->household, $subscription->id]))
            ->assertOk()
            ->assertSee('statistics of past months change');

        Livewire::actingAs($editor)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id])
            ->call('confirmDelete')
            ->call('delete')
            ->assertRedirect(route('subscriptions.index', $this->household));

        $this->assertModelMissing($subscription);
    }

    public function test_a_viewer_reads_a_subscription_but_has_no_edit_or_delete_and_cannot_delete(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $subscription = $this->subscription(['name' => 'Spotify', 'notes' => 'Family plan', 'url' => 'https://example.com/cancel']);

        $this->actingAs($viewer)->get(route('subscriptions.show', [$this->household, $subscription->id]))
            ->assertOk()
            ->assertSee('Spotify')
            ->assertSee('Family plan')
            ->assertSee('https://example.com/cancel')
            ->assertDontSee('data-test="subscription-edit-button"', false)
            ->assertDontSee('data-test="subscription-delete-button"', false);

        Livewire::actingAs($viewer)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id])
            ->call('confirmDelete')->assertForbidden();
        Livewire::actingAs($viewer)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $subscription->id])
            ->call('delete')->assertForbidden();

        $this->assertModelExists($subscription);
    }

    public function test_notes_are_shown_as_plain_text(): void
    {
        $subscription = $this->subscription(['notes' => '<script>alert(1)</script>']);

        $this->actingAs($this->owner)->get(route('subscriptions.show', [$this->household, $subscription->id]))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;', false);
    }
}
