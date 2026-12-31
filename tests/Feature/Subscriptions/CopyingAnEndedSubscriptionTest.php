<?php

namespace Tests\Feature\Subscriptions;

use App\Actions\Subscriptions\RecordPriceChange;
use App\Enums\HouseholdRole;
use App\Enums\SubscriptionStatus;
use App\Models\Category;
use App\Models\Household;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\User;
use App\ValueObjects\Money;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsSubscriptions;
use Tests\TestCase;

/**
 * An Ended Subscription is final, but it can be copied into a new one that starts clean.
 */
class CopyingAnEndedSubscriptionTest extends TestCase
{
    use BuildsSubscriptions, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeHousehold();
        $this->travelTo('2027-03-10 12:00:00');
    }

    private function ended(array $attributes = []): Subscription
    {
        return $this->subscription([
            'name' => 'Spotify', 'price_minor' => 1099, 'notes' => 'Family plan', 'url' => 'https://example.com/spotify',
            'cycle_count' => 3, 'cycle_unit' => 'month', 'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01',
            'next_payment_date' => '2027-01-05', 'cycle_start_date' => '2026-10-05',
            ...$attributes,
        ]);
    }

    private function copyForm(Subscription $subscription, ?User $as = null): Testable
    {
        return Livewire::actingAs($as ?? $this->owner)->test('subscription-form', ['household' => $this->household, 'copy' => $subscription->id]);
    }

    public function test_an_ended_subscription_offers_copy_as_new_and_nothing_else(): void
    {
        $ended = $this->ended();

        Livewire::actingAs($this->owner)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $ended->id])
            ->assertSeeHtml('data-test="lifecycle-copy"')
            ->assertSee('Copy as new')
            ->assertSee(route('subscriptions.create', ['current_household' => $this->household, 'copy' => $ended->id]), false)
            ->assertDontSeeHtml('data-test="lifecycle-pause"')
            ->assertDontSeeHtml('data-test="lifecycle-end"');
    }

    public function test_other_statuses_do_not_offer_copy(): void
    {
        foreach ([SubscriptionStatus::Active, SubscriptionStatus::Paused, SubscriptionStatus::Cancelled, SubscriptionStatus::Trial] as $status) {
            Livewire::actingAs($this->owner)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $this->subscription(['status' => $status, 'resume_on' => '2027-05-01', 'ends_on' => '2027-05-01'])->id])
                ->assertDontSeeHtml('data-test="lifecycle-copy"');
        }
    }

    public function test_the_new_subscription_form_opens_with_what_the_ended_one_was(): void
    {
        $method = PaymentMethod::factory()->for($this->household)->create();
        $ended = $this->ended(['payment_method_id' => $method->id]);

        $this->copyForm($ended)
            ->assertSet('name', 'Spotify')
            ->assertSet('price', '10.99')
            ->assertSet('cycleCount', '3')
            ->assertSet('cycleUnit', 'month')
            ->assertSet('notes', 'Family plan')
            ->assertSet('url', 'https://example.com/spotify')
            ->assertSet('paymentMethodId', $method->id)
            ->assertSet('categoryId', $ended->category_id)
            ->assertSet('holderId', $ended->holder_id)
            ->assertSet('subscriptionId', null)
            ->assertSet('nextPaymentDate', '2027-03-10')
            ->assertSee('Copied from Spotify');
    }

    public function test_saving_creates_a_new_active_subscription_that_starts_clean_and_leaves_the_ended_one_alone(): void
    {
        $ended = $this->ended();

        $this->copyForm($ended)->call('save')->assertHasNoErrors();

        $copy = Subscription::query()->whereKeyNot($ended->id)->sole();

        $this->assertSame(SubscriptionStatus::Active, $copy->status);
        $this->assertSame('Spotify', $copy->name);
        $this->assertSame(1099, $copy->price_minor);
        $this->assertNull($copy->resume_on);
        $this->assertNull($copy->ends_on);
        $this->assertSame('2027-03-10', $copy->next_payment_date->toDateString());
        $this->assertSame('2027-03-10', $copy->cycle_start_date->toDateString());

        $ended->refresh();
        $this->assertSame(SubscriptionStatus::Ended, $ended->status);
        $this->assertSame('2027-02-01', $ended->ends_on->toDateString());
        $this->assertSame('2026-10-05', $ended->cycle_start_date->toDateString());
    }

    public function test_only_the_last_price_carries_over_not_the_history_of_changes(): void
    {
        $ended = $this->ended();
        app(RecordPriceChange::class)->handle($ended, new DateTimeImmutable('2027-01-01'), Money::parse('12.99', 'USD'));

        $this->copyForm($ended)->assertSet('price', '12.99')->assertSet('currency', 'USD')->call('save')->assertHasNoErrors();

        $copy = Subscription::query()->whereKeyNot($ended->id)->sole();

        $this->assertSame(1299, $copy->price_minor);
        $this->assertSame('USD', $copy->currency);
        $this->assertCount(1, $copy->prices);
        $this->assertCount(2, $ended->prices()->get());
    }

    public function test_only_an_ended_subscription_can_be_copied(): void
    {
        $active = $this->subscription(['status' => SubscriptionStatus::Active]);

        $this->copyForm($active)->assertNotFound();
        $this->actingAs($this->owner)->get(route('subscriptions.create', ['current_household' => $this->household, 'copy' => $active->id]))->assertNotFound();
    }

    public function test_a_subscription_of_another_household_cannot_be_copied(): void
    {
        $other = Household::factory()->create();
        $stranger = $this->userWith(HouseholdRole::Owner, $other);
        $foreign = $this->subscription([
            'status' => SubscriptionStatus::Ended, 'ends_on' => '2027-02-01',
            'holder_id' => $this->memberOf($stranger, $other)->id,
            'category_id' => Category::factory()->create(['household_id' => $other->id])->id,
        ], $other);

        $this->copyForm($foreign)->assertNotFound();
    }

    public function test_a_viewer_cannot_copy(): void
    {
        $viewer = $this->userWith(HouseholdRole::Viewer);
        $ended = $this->ended();

        Livewire::actingAs($viewer)->test('pages::subscriptions.show', ['current_household' => $this->household, 'subscription' => $ended->id])
            ->assertDontSeeHtml('data-test="lifecycle-copy"');

        $this->copyForm($ended, $viewer)->assertForbidden();
        $this->actingAs($viewer)->get(route('subscriptions.create', ['current_household' => $this->household, 'copy' => $ended->id]))->assertForbidden();
    }

    public function test_someone_who_may_not_choose_holders_holds_the_copy_themselves(): void
    {
        // The Editor may choose; a role limited to its own Subscriptions may not, so the copy goes to its own Member.
        $editor = $this->userWith(HouseholdRole::Editor);
        $ended = $this->ended(['holder_id' => $this->memberOf($this->owner)->id]);

        $this->copyForm($ended, $editor)->assertSet('holderId', $ended->holder_id);
    }
}
